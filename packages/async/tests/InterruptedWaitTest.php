<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Internal\Suspension;
use function Thesis\Async\Tests\thrown;
use function Thesis\Time\sec;
use const Thesis\Async\Internal\LOOP;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class InterruptedWaitTest
{
    public function interruptedAsyncJoinsCleanupBeforePropagatingTheError(): void
    {
        $events = [];
        $error = new \DomainException();
        $caller = new \Fiber(static function () use (&$events) {
            try {
                async(static function () use (&$events) {
                    try {
                        checkpoint();
                    } finally {
                        shield(checkpoint(...));
                        $events[] = 'cleaned';
                    }
                });
            } catch (\DomainException $caught) {
                $events[] = $caught;
            }
        });

        $caller->start();
        checkpoint();
        $caller->throw($error);
        Assert::true($caller->isSuspended());
        // Resume the cancelled task, its shielded cleanup, then its caller.
        checkpoint();
        checkpoint();
        checkpoint();
        Assert::true($caller->isTerminated());

        Assert::same($events, ['cleaned', $error]);
    }

    public function interruptedNestedCallKeepsTheCleanupFailureInTheGroup(): void
    {
        $interruption = new \DomainException();
        $cleanup = new \RuntimeException();

        Expect::exception($cleanup, same: true);
        async(static function () use ($interruption, $cleanup) {
            $caller = \Fiber::getCurrent() ?? throw new \LogicException();
            $body = static function () use ($caller, $interruption, $cleanup) {
                LOOP->queue(static function () use ($caller, $interruption) {
                    $caller->throw($interruption);
                });

                try {
                    checkpoint();
                } catch (Cancelled) {
                    throw $cleanup;
                }
            };

            Assert::same(thrown(static fn() => async($body)), $interruption);
        });
    }

    public function aLaterCallCannotHideFailureAfterTheCleanupJoinWasInterrupted(): void
    {
        $cleanup = new \RuntimeException();
        $interruption = new \DomainException();

        Expect::exception($cleanup, same: true);
        async(static function () use ($interruption, $cleanup) {
            $caller = \Fiber::getCurrent() ?? throw new \LogicException();
            $body = static function () use ($caller, $interruption, $cleanup) {
                LOOP->queue(static function () use ($caller, $interruption) {
                    $caller->throw(new \LogicException());
                    $caller->throw($interruption);
                });

                try {
                    checkpoint();
                } catch (Cancelled) {
                    throw $cleanup;
                }
            };

            Assert::same(thrown(static fn() => async($body)), $interruption);

            try {
                async(static fn() => throw new \DomainException());
            } catch (\DomainException) {
            }
        });
    }

    public function aForceClosedWorkerReleasesItsBodyAndBindings(): void
    {
        /** @var ScopedValue<object> */
        $binding = new ScopedValue();
        $object = new \stdClass();
        $bound = new \stdClass();
        $bodyRef = \WeakReference::create($object);
        $boundRef = \WeakReference::create($bound);
        $body = static function () use ($object) {
            \Fiber::suspend();

            return $object;
        };
        // Keep the task handle without joining the worker whose last fiber reference is about to be dropped.
        $task = $binding->with($bound, static fn() => new Internal\Task($body));
        unset($body, $object, $bound);
        checkpoint();
        gc_collect_cycles();

        Assert::instanceOf($task, Task::class);
        Assert::null($bodyRef->get());
        Assert::null($boundRef->get());
    }

    public function forceClosingAWorkerDuringBodyReleaseStillReleasesItsBindings(): void
    {
        /** @var ScopedValue<object> */
        $binding = new ScopedValue();
        $bound = new \stdClass();
        $reference = \WeakReference::create($bound);
        $body = new class {
            public function __invoke(): void {}

            public function __destruct()
            {
                \Fiber::suspend();
            }
        };
        $task = $binding->with($bound, static fn() => new Internal\Task($body(...)));
        unset($body, $bound);
        checkpoint();
        gc_collect_cycles();

        Assert::false($task->isDone);
        Assert::null($reference->get());
    }

    public function forceClosingAWorkerDuringBindingReleaseClearsItsCurrentTask(): void
    {
        /** @var ScopedValue<object> */
        $binding = new ScopedValue();
        $object = new class {
            public function __destruct()
            {
                \Fiber::suspend();
            }
        };
        $task = $binding->with($object, static fn() => new Internal\Task(static fn() => null));
        unset($object);

        // Run this queued task in a worker whose finally can inspect the mapping while the fiber is still alive.
        $queue = new \ReflectionProperty(Internal\Loop::class, 'queue')->getValue(LOOP);
        \assert($queue instanceof \SplQueue);
        Assert::same($queue->dequeue(), $task);
        $current = $task;
        $worker = new \Fiber(static function () use ($task, &$current) {
            try {
                $task->run();
            } finally {
                $current = Internal\Task::current();
            }
        });
        $worker->start();
        Assert::true($worker->isSuspended());
        unset($worker);
        Assert::null($current);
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
            LOOP->queue(static fn() => throw $first);

            try {
                checkpoint();
            } finally {
                LOOP->queue(static fn() => throw $second);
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
                                LOOP->queue($signalMain);
                                shield(checkpoint(...));
                                $cleaned->complete(null);
                            }
                        });
                        checkpoint();
                        LOOP->queue(static fn() => throw $first);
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
