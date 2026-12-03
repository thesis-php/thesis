<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Io\Poll\FailedPollWaitException;
use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Internal\Suspension;
use function Thesis\AsyncX\Tests\thrown;
use function Thesis\Time\sec;
use const Thesis\AsyncX\Internal\LOOP;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class InterruptedWaitTest
{
    public function aSignalHandlerCanThrowAnInterruptedPollErrorDuringWait(): void
    {
        $error = new FailedPollWaitException('from the handler', FailedPollWaitException::ERROR_INTERRUPTED);
        $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: 0);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));
        $watcher = new StreamWatcher($pair[0]);
        $previous = pcntl_signal_get_handler(SIGALRM);
        $async = pcntl_async_signals(true);

        try {
            $watcher->onReadable(static function () {});
            pcntl_signal(SIGALRM, static fn() => throw $error);
            pcntl_alarm(1);
            Assert::same(thrown(static fn() => delay(sec(2))), $error);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $previous);
            pcntl_async_signals($async);
            $watcher->close();
            fclose($pair[0]);
            fclose($pair[1]);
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

    public function unblockingADeadlockedWorkerPreservesCancellationInFinally(): void
    {
        self::checkForceClose(static function () {
            $failure = null;
            $gate = new Suspension();
            $body = static function () use (&$failure, $gate) {

                try {
                    shield($gate->suspend(...));
                } finally {
                    $failure = thrown(static fn() => async(static fn() => 42));
                }
            };

            try {
                async($body);
            } catch (Deadlock) {
                $gate->wake();
                checkpoint();

                return $failure instanceof Cancelled;
            }

            return false;
        });
    }

    public function secondInterruptionEscapesTheCleanupJoin(): void
    {
        $first = new \DomainException('first');
        $second = new \DomainException('second');
        $events = [];
        $body = static function () use ($first, $second, &$events) {
            defer(static fn() => throw $first);

            try {
                delay(sec(60));
            } finally {
                defer(static fn() => throw $second);
                shield(checkpoint(...));
                $events[] = 'cleaned';
            }
        };

        $error = thrown(static fn() => async($body));
        Assert::same($error, $second);
        Assert::same($error->getPrevious(), $first);
        $events[] = 'returned';
        checkpoint();
        Assert::same($events, ['returned', 'cleaned']);
    }

    public function signalDuringDaemonCancellationPropagatesItsException(): void
    {
        $interruption = new \DomainException('during daemon cleanup');
        $first = new \DomainException('first');
        /** @var Deferred<null> */
        $cleaned = new Deferred();
        $scenario = static function () use ($first, $interruption, $cleaned) {
            self::withSignalHandler(
                handler: static fn() => throw $interruption,
                body: static function (\Closure $signalMain) use ($first, $cleaned) {
                    async(static function (Group $group) use ($signalMain, $first, $cleaned) {
                        $group->daemon(static function () use ($signalMain, $cleaned) {
                            try {
                                delay(sec(60));
                            } finally {
                                defer($signalMain);
                                shield(checkpoint(...));
                                $cleaned->complete(null);
                            }
                        });
                        checkpoint();
                        defer(static fn() => throw $first);
                        delay(sec(60));
                    });
                },
            );
        };

        Assert::same(thrown(static fn() => virtualTime($scenario)), $interruption);
        Assert::same($interruption->getPrevious(), $first);
        Assert::false($cleaned->isDone);
        checkpoint();
        Assert::true($cleaned->isDone);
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
                    LOOP->queue($signalMain);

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

    public function successiveVirtualRunsReuseAnIdleWorker(): void
    {
        $worker = static fn() => async(static fn() => \Fiber::getCurrent() ?? throw new \LogicException());
        Assert::same(virtualTime($worker), randomizeSchedule(static fn() => virtualTime($worker), seed: 42));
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
                delay(ZERO_DURATION);
            } catch (\DomainException) {
                \Fiber::suspend();
            }
        });
        $fiber->start();
        $fiber->throw(new \DomainException());
        delay(ZERO_DURATION);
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
                LOOP->queue(static function () use ($fiber) {
                    $fiber->throw(new \DomainException());
                });
            });
            $fiber->start($target);
            delay(ZERO_DURATION);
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
