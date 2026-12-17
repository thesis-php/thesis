<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Suppressed;
use function Thesis\Async\Tests\thrown;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class NestedAsyncTest
{
    public function aFinishedGroupRejectsNewChildren(): void
    {
        $group = async(static fn(Group $group) => $group);
        Expect::exception(\LogicException::class)->withMessage('The group has finished.');
        $group->task(static fn() => null);
    }

    public function cancellingACompletedTaskPreservesItsResult(): void
    {
        $task = async(static fn(Group $group) => $group->task(static fn() => 42));
        $task->cancel();
        Assert::same($task->await(), 42);
    }

    public function anotherTaskCannotStartWorkThroughACancelledGroup(): void
    {
        /** @var Deferred<Group> */
        $ready = new Deferred();
        $result = async(static function (Group $owner) use ($ready) {
            $task = $owner->daemon(static function (Group $group) use ($ready) {
                $ready->complete($group);
                shield(checkpoint(...));
            });
            $group = $ready->await();
            $task->cancel();

            return thrown(static fn() => $group->task(static fn() => null));
        });

        Assert::instanceOf($result, TaskCancelled::class);
    }

    public function aMainCallbackCannotStartWorkThroughACancelledGroup(): void
    {
        $error = null;
        async(static function (Group $root) use (&$error) {
            $root->task(static function (Group $child) use ($root, &$error) {
                $root->cancelChildren();
                Internal\LOOP->queue(static function () use ($child, &$error) {
                    $error = thrown(static fn() => $child->task(static fn() => null));
                });
                shield(checkpoint(...));
            });
        });
        Assert::instanceOf($error, TaskCancelled::class);
    }

    public function aDiscardedResultCannotStartWorkAfterItsChildlessOwnerBodyReturns(): void
    {
        /** @var ScopedValue<object> */
        $binding = new ScopedValue();
        $failure = new \DomainException();
        /** @var Deferred<\Throwable> */
        $rejected = new Deferred();
        $run = static function () use ($binding, $failure, $rejected) {
            $bound = new readonly class ($failure) {
                public function __construct(
                    private \Throwable $error,
                ) {}

                public function __destruct()
                {
                    throw $this->error;
                }
            };
            $body = static fn(Group $owner) => new readonly class ($owner, $rejected) {
                /**
                 * @param Deferred<\Throwable> $rejected
                 */
                public function __construct(
                    private Group $owner,
                    private Deferred $rejected,
                ) {}

                public function __destruct()
                {
                    $this->rejected->complete(thrown(fn() => $this->owner->task(static fn() => null)));
                }
            };
            $task = $binding->with($bound, static fn() => new Internal\Task($body));
            unset($bound);
            $task->await();
        };
        Assert::same(thrown($run), $failure);
        Assert::instanceOf($rejected->await(), \LogicException::class);
    }

    public function aRetainedFailedChildReleasesItsParentAndKeepsItsError(): void
    {
        $error = new \DomainException();
        $run = static function (Group $group) use ($error, &$parent, &$child) {
            $parent = \WeakReference::create($group);
            $child = $group->task(static fn() => throw $error);
        };

        Assert::same(thrown(static fn() => async($run)), $error);
        \assert($parent !== null && $child !== null);
        Assert::true($child->isDone);
        Assert::null($parent->get());
        Assert::same(async(static fn() => thrown($child->await(...))), $error);
    }

    public function anInterruptedForeignJoinReleasesItsSuspensionImmediately(): void
    {
        async(static function (Group $group) {
            $child = $group->task(static fn() => 42);
            $caller = new \Fiber($child->await(...));
            $caller->start();
            $error = new \DomainException();
            Assert::same(thrown(static fn() => $caller->throw($error)), $error);
            Assert::same(new \ReflectionProperty(Internal\Task::class, 'joinSuspensions')->getValue($child), []);
        });
    }

    public function aForeignWaiterCannotReturnWhileAFailedCancelledTaskStillHasChildren(): void
    {
        $failure = new \DomainException();
        $observed = null;
        $run = static function (Group $root) use ($failure, &$observed, &$observer) {
            $target = $root->task(static function (Group $group) use (&$target, $failure, &$observed, &$observer) {
                $group->task(static function () use (&$target, &$observed, &$observer) {
                    try {
                        checkpoint();
                    } finally {
                        \assert($target instanceof Internal\Task);
                        $state = [$target->isDone, $target->error];
                        $observer = new \Fiber(static fn() => thrown($target->await(...)));
                        $observer->start();
                        $observed = [...$state, $observer->isSuspended()];
                    }
                });
                checkpoint();
                \assert($target !== null);
                $target->cancel();

                throw $failure;
            });

            Assert::same(thrown(static fn() => shield($target->await(...))), $failure);
        };

        Assert::same(thrown(static fn() => async($run)), $failure);
        Assert::same($observed, [false, $failure, true]);
        \assert($observer !== null);
        checkpoint();
        Assert::same($observer->getReturn(), $failure);
    }

    public function awaitingAChildIncludesTheDestructionOfItsBody(): void
    {
        $bodyError = new \DomainException();
        $releaseError = new \RuntimeException();
        $run = static function (Group $group) use ($bodyError, $releaseError) {
            $child = $group->task(new readonly class ($bodyError, $releaseError) {
                public function __construct(
                    private \DomainException $bodyError,
                    private \RuntimeException $releaseError,
                ) {}

                public function __invoke(): never
                {
                    throw $this->bodyError;
                }

                public function __destruct()
                {
                    shield(checkpoint(...));

                    throw $this->releaseError;
                }
            });

            $caught = thrown(static fn() => shield($child->await(...)));
            Assert::same($caught, $bodyError);
            Assert::same(Suppressed::all($caught), [$releaseError]);
        };

        Assert::same(thrown(static fn() => async($run)), $bodyError);
    }

    public function failedAndCancelledTasksReleaseTheirBodyResults(): void
    {
        $run = static function (Group $group) {
            foreach ([true, false] as $cancel) {
                $ref = null;
                $task = $group->task(static function (Group $children) use (&$ref, $cancel) {
                    $children->task(static function () use ($cancel) {
                        if (!$cancel) {
                            throw new \DomainException();
                        }

                        checkpoint();
                    });

                    $value = new \stdClass();
                    $ref = \WeakReference::create($value);

                    return $value;
                });
                checkpoint();

                if ($cancel) {
                    $task->cancel();
                }

                $error = thrown(static fn() => shield($task->await(...)));
                Assert::instanceOf($error, $cancel ? TaskCancelled::class : \DomainException::class);
                \assert($ref instanceof \WeakReference);
                Assert::null($ref->get());
            }
        };

        Expect::exception(\DomainException::class);
        async($run);
    }

    public function childFailureKeepsTheDiscardedResultsDestructorFailure(): void
    {
        $childError = new \DomainException();
        $releaseError = new \RuntimeException();

        $caught = thrown(static fn() => async(static function (Group $group) use ($childError, $releaseError) {
            $group->task(static fn() => throw $childError);

            return new readonly class ($releaseError) {
                public function __construct(
                    private \RuntimeException $error,
                ) {}

                public function __destruct()
                {
                    throw $this->error;
                }
            };
        }));

        Assert::same($caught, $childError);
        Assert::same(Suppressed::all($caught), [$releaseError]);
    }

    public function discardedResultCanRethrowItsOwnersCancellation(): void
    {
        virtualTime(static fn() => async(static function (Group $group) {
            $task = $group->task(static function () {
                try {
                    delay(sec(10));
                } catch (Cancelled $cause) {
                    return new readonly class ($cause) {
                        public function __construct(
                            private Cancelled $cause,
                        ) {}

                        public function __destruct()
                        {
                            throw $this->cause;
                        }
                    };
                }

                return null;
            });
            delay(sec(1));
            $task->cancel();

            Assert::instanceOf(thrown($task->await(...)), TaskCancelled::class);
        }));
    }

    public function awaitWaitsForTheDiscardedResultsDestructor(): void
    {
        Expect::exception(\DomainException::class)->withMessage('release failed');
        virtualTime(static fn() => async(static function (Group $group) {
            $start = now();
            $task = $group->task(static function (Group $children) {
                $children->task(static fn() => delay(sec(100)));

                return new class {
                    public function __destruct()
                    {
                        delay(sec(2));

                        throw new \DomainException('release failed');
                    }
                };
            });

            delay(sec(1));
            $task->cancel();
            delay(sec(1));

            Assert::instanceOf(thrown(static fn() => shield($task->await(...))), \DomainException::class);
            Assert::equals(now()->sub($start), sec(3));
        }));
    }

    public function asyncReturnsTheBodyResultAfterTheChildrenFinish(): void
    {
        $events = [];
        $caller = new \Fiber(async(...));
        $caller->start(static function (Group $group) use (&$events) {
            $group->task(static function () use (&$events) {
                checkpoint();
                $events[] = 'child finished';
            });
            $events[] = 'body finished';

            return 42;
        });
        checkpoint();
        Assert::same($events, ['body finished']);
        Assert::true($caller->isSuspended());

        for ($i = 0; $i < 3 && $caller->isSuspended(); ++$i) {
            checkpoint();
        }
        Assert::true($caller->isTerminated());
        Assert::same($caller->getReturn(), 42);
        Assert::same($events, ['body finished', 'child finished']);
    }

    public function spawnedTaskOwnsItsNestedGroupAfterSuspension(): void
    {
        $events = [];
        async(static function (Group $root) use (&$events) {
            $caller = $root->task(static function (Group $group) use (&$events) {
                delay(ZERO_DURATION);

                $group->task(static function () use (&$events) {
                    delay(ZERO_DURATION);
                    $events[] = 'child finished';
                });
            });

            $caller->await();
            $events[] = 'caller joined';
        });

        Assert::same($events, ['child finished', 'caller joined']);
    }

    public function consecutiveReadyTasksRunOnceAndReuseTheIdleWorker(): void
    {
        $fibers = [];
        $body = static function () use (&$fibers) {
            $fibers[] = \Fiber::getCurrent();
        };

        for ($i = 0; $i < 2; ++$i) {
            $task = new Internal\Task($body);
            Assert::false($task->isDone);
            checkpoint();
            Assert::true($task->isDone);
        }

        $first = $fibers[0] ?? null;
        Assert::instanceOf($first, \Fiber::class);
        Assert::same($fibers, [$first, $first]);
    }

    public function aBurstLeavesAtMost128ReusableWorkers(): void
    {
        $fibers = [];
        async(static function (Group $group) use (&$fibers) {
            for ($i = 0; $i < 130; ++$i) {
                $group->task(static function () use (&$fibers) {
                    $fiber = \Fiber::getCurrent();
                    \assert($fiber !== null);
                    $fibers[] = $fiber;
                    unset($fiber);
                    checkpoint();
                });
            }
        });

        $idle = array_filter($fibers, static fn(\Fiber $fiber) => $fiber->isSuspended());
        Assert::count($idle, 128);
        Assert::same(async(static fn() => \Fiber::getCurrent()), end($idle));
    }

    public function mainHoldsTheRootUntilItsLastChildFinishes(): void
    {
        $reference = async(static function (Group $root) {
            $reference = \WeakReference::create($root);
            $root->task(static function () use ($reference) {
                checkpoint();
                gc_collect_cycles();
                Assert::true($reference->get() instanceof Group);
            });

            return $reference;
        });

        Assert::null($reference->get());
    }

    public function childFailureReachesTheRootAfterTheParentBodyReturns(): void
    {
        $error = new \DomainException();
        $run = static function (Group $root) use ($error) {
            $root->task(static function (Group $parent) use ($error) {
                $reference = \WeakReference::create($parent);
                $parent->task(static function () use ($reference, $error) {
                    gc_collect_cycles();
                    Assert::instanceOf($reference->get(), Group::class);

                    throw $error;
                });
            });
        };

        Assert::same(thrown(static fn() => async($run)), $error);
    }

    public function completedChildReleasesItsParent(): void
    {
        async(static function (Group $scope) {
            $parent = $scope->task(static fn(Group $group) => $group->task(static fn() => 42));
            $reference = \WeakReference::create($parent);
            $child = $parent->await();
            unset($parent);

            Assert::same($reference->get(), null);
            Assert::same($child->await(), 42);
        });
    }

    public function completedHandleReleasesTheTaskBody(): void
    {
        async(static function (Group $scope) {
            $target = new \ArrayIterator([]);
            $reference = \WeakReference::create($target);
            $handle = $scope->task(static fn() => $target->count());
            unset($target);

            Assert::same($handle->await(), 0);
            Assert::same($reference->get(), null);
        });
    }

    public function taskHandlesCannotBeCloned(): void
    {
        async(static function (Group $scope) {
            $handle = $scope->task(static fn() => null);
            $handle->await();

            Assert::false(new \ReflectionClass($handle)->isCloneable());
        });
    }

    public function callerCanRecoverFromAFailureInANestedGroup(): void
    {
        $failure = new \DomainException();
        $result = async(static function () use ($failure) {
            try {
                async(static fn(Group $nested) => $nested->task(static fn() => throw $failure));
            } catch (\DomainException $caught) {
                return $caught;
            }

            return null;
        });

        Assert::same($result, $failure);
    }

    public function awaitingAFailingChildCannotSaveTheGroup(): void
    {
        $failure = new \DomainException();
        $run = static function (Group $group) use ($failure) {
            $sibling = $group->task(static function () {
                checkpoint();

                return 42;
            });
            $child = $group->task(static fn() => throw $failure);

            Assert::instanceOf(thrown($child->await(...)), Cancelled::class);
            Assert::instanceOf(thrown(static fn() => shield($sibling->await(...))), TaskCancelled::class);
            Assert::same(thrown(static fn() => shield($child->await(...))), $failure);
        };

        Assert::same(thrown(static fn() => async($run)), $failure);
    }

    public function eitherOrderOfFailureAndAwaitFailsTheSameGroup(): void
    {
        $failure = new \DomainException();
        $run = static function (Group $group) use ($failure) {
            $first = $group->task(static fn() => 42);
            $second = $group->task(static function () use ($failure) {
                checkpoint();

                throw $failure;
            });

            $first->await();

            try {
                $second->await();
            } catch (\DomainException) {
                return;
            }
        };

        foreach ([0, 1] as $seed) {
            Assert::same(thrown(static fn() => randomizeSchedule(static fn() => async($run), $seed)), $failure);
        }
    }

    public function nestedCallsCancelTheirOwnChildrenAndLeaveTheCallerActive(): void
    {
        $failure = new \DomainException();
        $body = static function (Group $group) use ($failure) {
            $group->task(static fn() => new Deferred()->await());
            checkpoint();

            throw $failure;
        };

        virtualTime(static fn() => async(static function (Group $outer) use ($body, $failure) {
            $other = $outer->task(static function () {
                delay(sec(10));

                return 42;
            });
            $start = now();
            Assert::same(thrown(static fn() => async($body)), $failure);
            Assert::same(thrown(static fn() => timeout(sec(1), $body)), $failure);
            Assert::same(thrown(static fn() => timeoutOr(sec(1), $body)), $failure);
            Assert::equals(now(), $start);
            Assert::same($other->await(), 42);
        }));
    }

    public function failedGroupRejectsNewChildrenDuringCleanup(): void
    {
        $failure = new \DomainException();
        $body = static function (Group $group) use ($failure) {
            $group->task(static function () use ($group) {
                try {
                    checkpoint();
                } finally {
                    $group->task(static fn() => null);
                }
            });
            checkpoint();

            throw $failure;
        };

        Assert::same(thrown(static fn() => async($body)), $failure);
        Assert::instanceOf(array_first(Suppressed::all($failure)), \LogicException::class);
    }

    public function unawaitedDaemonFailureInterruptsTheOwner(): void
    {
        $failure = new \DomainException();
        $caught = thrown(static fn() => virtualTime(static fn() => async(static function (Group $group) use ($failure) {
            $group->daemon(static fn() => throw $failure);
            delay(sec(20));
            Assert::fail('The owner slept through the daemon failure.');
        })));

        Assert::same($caught, $failure);
    }

    public function lateAwaitInCleanupCannotConsumeTheGroupFailure(): void
    {
        $failure = new \DomainException();
        $caught = thrown(static fn() => async(static function (Group $group) use ($failure) {
            $child = $group->task(static function (Group $child) use ($failure) {
                $child->task(static fn() => throw $failure);

                try {
                    checkpoint();
                } finally {
                    // The owner starts awaiting this child after the grandchild has already cancelled it.
                    shield(checkpoint(...));

                    throw $failure;
                }
            });

            try {
                delay(sec(20));
            } finally {
                Assert::same(thrown(static fn() => shield($child->await(...))), $failure);
            }
        }));

        Assert::same($caught, $failure);
    }

    public function interruptedParentAwaitReportsTheUnhandledFailureToItsOwner(): void
    {
        $failure = new \DomainException();
        $caught = thrown(static fn() => virtualTime(static fn() => async(static function (Group $group) use ($failure) {
            $owner = $group->task(static function (Group $group) use (&$owner, $failure) {
                try {
                    $group->task(static function () use (&$owner, $failure) {
                        \assert($owner !== null);
                        $owner->cancel();

                        throw $failure;
                    })->await();
                } finally {
                    shield(static fn() => delay(sec(30)));
                }
            });

            delay(sec(20));

            throw new \LogicException('The unhandled failure did not interrupt the owner.');
        })));

        Assert::same($caught, $failure);
    }

    public function interruptingAnAwaitLeavesTheParentFreeToWaitAgain(): void
    {
        async(static function (Group $group) {
            $error = new \DomainException();
            $caller = \Fiber::getCurrent() ?? throw new \LogicException();
            Internal\LOOP->queue(static function () use ($caller, $error) {
                $caller->throw($error);
            });
            unset($caller);
            $child = $group->task(static fn() => 42);

            Assert::same(thrown($child->await(...)), $error);
            Assert::same($child->await(), 42);
        });
    }

    public function siblingAwaitLeavesFailureForTheParent(): void
    {
        $failure = new \DomainException();

        Expect::exception($failure, same: true);
        async(static function (Group $group) use ($failure) {
            $child = $group->task(static function () use ($failure) {
                checkpoint();

                throw $failure;
            });
            $group->task(static function () use ($child) {
                try {
                    shield($child->await(...));
                } catch (\DomainException) {
                }
            });
        });
    }
}
