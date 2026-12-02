<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\FailedPollWaitException;
use Io\Poll\InactiveWatcherException;
use Io\Poll\PollException;
use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Internal\Loop;
use Thesis\AsyncX\Internal\Loop\VirtualClock;
use Thesis\AsyncX\Internal\Suspension;
use function Thesis\AsyncX\Tests\thrown;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO;

#[Test]
final class InterruptedWaitTest
{
    public function aSignalHandlerCanThrowAnInterruptedPollErrorDuringWait(): void
    {
        $error = new FailedPollWaitException('from the handler', FailedPollWaitException::ERROR_INTERRUPTED);
        $previous = pcntl_signal_get_handler(SIGALRM);
        $async = pcntl_async_signals(true);

        try {
            pcntl_signal(SIGALRM, static fn() => throw $error);
            pcntl_alarm(1);
            Assert::same(thrown(static fn() => delay(sec(2))), $error);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $previous);
            pcntl_async_signals($async);
        }
    }

    public function interruptedAsyncJoinsCleanupBeforePropagatingTheError(): void
    {
        $events = [];
        $error = new \DomainException();
        $completionSuspension = new Suspension();
        $caller = new \Fiber(static function () use (&$events, $completionSuspension) {
            try {
                async(static function () use (&$events) {
                    try {
                        delay(sec(60));
                    } finally {
                        shield(checkpoint(...));
                        $events[] = 'cleaned';
                    }
                });
            } catch (\DomainException $caught) {
                $events[] = $caught;
            }

            $completionSuspension->wake();
        });

        $caller->start();
        checkpoint();
        $caller->throw($error);
        $caller->throw(thrown(\Fiber::suspend(...)));
        Assert::true($caller->isSuspended());
        $completionSuspension->suspend();
        Assert::true($caller->isTerminated());

        Assert::same($events, ['cleaned', $error]);
    }

    public function forceClosedCallerPropagatesTheSuspensionFailure(): void
    {
        self::checkForceClose(static function () {
            $error = null;
            $fiber = new \Fiber(static function () use (&$error) {
                try {
                    \Fiber::suspend();
                } finally {
                    try {
                        async(static fn() => 42);
                    } catch (\FiberError $caught) {
                        $error = $caught;
                    }
                }
            });
            $fiber->start();
            unset($fiber);
            checkpoint();

            return $error !== null;
        });
    }

    public function collectingADeadlockedWorkerRejectsAsyncInFinally(): void
    {
        self::checkForceClose(static function () {
            $failure = null;
            $body = static function () use (&$failure) {
                $mutex = new LocalMutex();
                $lock = $mutex->acquire();

                try {
                    shield($mutex->acquire(...));
                } finally {
                    $lock->release();
                    $failure = thrown(static fn() => async(static fn() => 42));
                }
            };

            try {
                virtualTime(static fn() => async($body));
            } catch (Deadlock) {
                gc_collect_cycles();
                checkpoint();

                return $failure instanceof \FiberError;
            }

            return false;
        });
    }

    public function signalsInterruptingMainStillJoinCleanup(): void
    {
        $first = new \DomainException('first');
        /** @var \SplQueue<\Throwable> $errors */
        $errors = new \SplQueue();
        $errors->enqueue($first);
        $errors->enqueue(new PollException('second'));
        $errors->enqueue(thrown(new Suspension()->suspend(...)));
        $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: 0);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));

        try {
            $context = new Context();
            $watcher = $context->add(new \StreamPollHandle($pair[0]), [Event::Read]);
            $watcher->remove();
            $saved = thrown(static fn() => $watcher->modifyEvents([Event::Write]));
            Assert::instanceOf($saved, InactiveWatcherException::class);
            $errors->enqueue($saved);
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }

        $cleaned = false;
        $exercise = static function (\Closure $signalMain) use ($errors, $first, &$cleaned) {
            $body = static function () use ($signalMain, &$cleaned) {
                Loop::get()->queue($signalMain);

                try {
                    delay(sec(60));
                } finally {
                    Loop::get()->queue($signalMain);
                    Loop::get()->queue($signalMain);
                    Loop::get()->queue($signalMain);
                    shield(checkpoint(...));
                    $cleaned = true;
                }
            };

            $caught = thrown(static fn() => async($body));
            Assert::true($errors->isEmpty());
            Assert::true($cleaned);
            Assert::same($caught, $first);
        };

        self::withSignalHandler(static fn() => throw $errors->dequeue(), $exercise);
    }

    public function signalDuringDaemonCancellationStillJoinsEveryChild(): void
    {
        $queue = new
            /**
             * @extends \SplQueue<mixed>
             */
            class extends \SplQueue {
                /**
                 * @var ?\Closure(): void
                 */
                public ?\Closure $interrupt = null;

                public int $wakes = 0;

                public function enqueue(mixed $value): void
                {
                    if ($this->interrupt !== null && $value instanceof Suspension && ++$this->wakes === 3) {
                        ($this->interrupt)();
                    }

                    parent::enqueue($value);
                }
            };

        $class = new \ReflectionClass(Loop::class);
        $loop = $class->newInstanceWithoutConstructor();
        $class->getMethod('__construct')->invoke($loop, new VirtualClock(ZERO), $queue);
        $active = $class->getProperty('active');
        $previous = $active->getValue();
        $active->setValue(null, $loop);

        try {
            self::withSignalHandler(
                handler: static fn() => throw new \DomainException('during cancellation'),
                body: static function (\Closure $signalMain) use ($queue, $loop) {
                    $first = new \DomainException('first');
                    $cleaned = 0;
                    $wait = static function () use (&$cleaned) {
                        try {
                            delay(sec(60));
                        } finally {
                            shield(checkpoint(...));
                            ++$cleaned;
                        }
                    };
                    $body = static function (Group $group) use ($wait, $queue, $signalMain, $first, $loop) {
                        $group->task($wait);
                        $group->daemon($wait);
                        $loop->queue(static function () use ($queue, $signalMain, $first) {
                            $queue->interrupt = $signalMain;

                            throw $first;
                        });
                        delay(sec(60));
                    };

                    Assert::same(thrown(static fn() => async($body)), $first);
                    Assert::true($queue->wakes >= 3);
                    Assert::same($cleaned, 2);
                    Assert::equals(now(), ZERO);
                },
            );
        } finally {
            $active->setValue(null, $previous);
        }
    }

    public function aQueuedSignalIsDisarmedWhenItsTestThrows(): void
    {
        $previous = pcntl_signal_get_handler(SIGUSR1);
        $delivered = false;
        pcntl_signal(SIGUSR1, static function () use (&$delivered) {
            $delivered = true;
        });

        try {
            $error = new \DomainException();
            $caught = thrown(static fn() => self::withSignalHandler(
                handler: static fn() => throw new \LogicException(),
                body: static function (\Closure $signalMain) use ($error) {
                    Loop::get()->queue($signalMain);

                    throw $error;
                },
            ));
            checkpoint();
            pcntl_signal_dispatch();
            Assert::same($caught, $error);
            Assert::false($delivered);
        } finally {
            pcntl_signal(SIGUSR1, $previous);
        }
    }

    public function resumingAnIdleWorkerLeavesItAvailableForTheNextTask(): void
    {
        virtualTime(static function () {
            $worker = async(static fn() => \Fiber::getCurrent() ?? throw new \LogicException());
            $payload = new \stdClass();
            $reference = \WeakReference::create($payload);
            $worker->resume($payload);
            unset($payload);
            Assert::null($reference->get());
            $worker->resume();

            Assert::same(async(static fn() => \Fiber::getCurrent()), $worker);

            $error = new \DomainException();
            Assert::same(thrown(static fn() => $worker->throw($error)), $error);

            Assert::same(async(static fn() => 42), 42);
        });
    }

    public function resumingAWorkerAfterVirtualTimeExitsTerminatesIt(): void
    {
        $worker = virtualTime(static fn() => async(static fn() => \Fiber::getCurrent() ?? throw new \LogicException()));
        $worker->resume();
        Assert::true($worker->isTerminated());
    }

    public function interruptedCheckpointCannotResumeTheNextWait(): void
    {
        $fiber = new \Fiber(static function () {
            try {
                checkpoint();
            } catch (\DomainException) {
                \Fiber::suspend();
            }
        });
        $fiber->start();
        $fiber->throw(new \DomainException());
        checkpoint();
        Assert::true($fiber->isSuspended());
    }

    public function resumingTheFiberEarlyStillWaitsForTheTaskResult(): void
    {
        async(static function (Group $scope) {
            $target = $scope->task(static fn() => 42);
            $fiber = new \Fiber($target->await(...));
            $fiber->start();
            $fiber->resume();
            $stillWaiting = $fiber->isSuspended();

            $target->await();
            checkpoint();

            Assert::true($stillWaiting);
            Assert::same($fiber->getReturn(), 42);
        });
    }

    public function interruptedTimerCannotWakeTheNextWait(): void
    {
        $fiber = new \Fiber(static function () {
            try {
                delay(ZERO);
            } catch (\DomainException) {
                \Fiber::suspend();
            }
        });
        $fiber->start();
        $fiber->throw(new \DomainException());
        delay(ZERO);
        Assert::true($fiber->isSuspended());
    }

    public function completionAlreadyQueuedCannotWakeTheNextWait(): void
    {
        async(static function (Group $scope) {
            $fiber = new \Fiber(static function (Task $task) {
                try {
                    $task->await();
                } catch (\DomainException) {
                    \Fiber::suspend();
                }
            });
            $target = $scope->task(static function () use ($fiber) {
                Loop::get()->queue(static function () use ($fiber) {
                    $fiber->throw(new \DomainException());
                });
            });
            $fiber->start($target);
            delay(ZERO);
            async(static fn() => null);

            Assert::true($fiber->isSuspended());
        });
    }

    /**
     * @param \Closure(): bool $scenario
     */
    private static function checkForceClose(\Closure $scenario): void
    {
        $pid = pcntl_fork();

        if ($pid === -1) {
            throw new \RuntimeException('Could not fork the force-close test.');
        }

        if ($pid === 0) {
            // A regression would spin in the cleanup join. Bound the child so the suite can report the failure.
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_alarm(3);
            exit($scenario() ? 0 : 1);
        }

        Assert::same(pcntl_waitpid($pid, $status), $pid);
        \assert(\is_int($status));
        Assert::true(pcntl_wifexited($status));
        Assert::same(pcntl_wexitstatus($status), 0);
    }

    /**
     * @param \Closure(): void $handler
     * @param \Closure(\Closure(): void): void $body
     */
    private static function withSignalHandler(\Closure $handler, \Closure $body): void
    {
        $previous = pcntl_signal_get_handler(SIGUSR1);
        $asyncSignals = pcntl_async_signals(true);
        $active = true;

        try {
            pcntl_signal(SIGUSR1, $handler);
            $body(static function () use (&$active) {
                // @phpstan-ignore if.alwaysTrue (Queued calls can run after this helper returns.)
                if ($active) {
                    posix_kill(posix_getpid(), SIGUSR1);
                }
            });
        } finally {
            $active = false;
            pcntl_signal(SIGUSR1, $previous);
            pcntl_async_signals($asyncSignals);
        }
    }
}
