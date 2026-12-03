<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use function Thesis\AsyncX\Tests\thrown;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class NestedAsyncTest
{
    public function awaitingAChildIncludesTheDestructionOfItsBody(): void
    {
        $bodyError = new \DomainException();
        $releaseError = new \RuntimeException();
        $caught = async(static function (Group $group) use ($bodyError, $releaseError) {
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
                    checkpoint();

                    throw $this->releaseError;
                }
            });

            return thrown($child->await(...));
        });

        Assert::same($caught, $bodyError);
        Assert::same(suppressed($caught), [$releaseError]);
    }

    public function failedAndCancelledTasksReleaseTheirBodyResults(): void
    {
        async(static function (Group $group) {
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

                $error = thrown($task->await(...));
                Assert::instanceOf($error, $cancel ? TaskCancelled::class : \DomainException::class);
                \assert($ref instanceof \WeakReference);
                Assert::null($ref->get());
            }
        });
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
        Assert::same(suppressed($caught), [$releaseError]);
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

            Assert::instanceOf(thrown($task->await(...)), \DomainException::class);
            Assert::equals(now()->sub($start), sec(3));
        }));
    }

    public function asyncReturnsTheBodyResultAfterTheChildrenFinish(): void
    {
        $events = [];
        $result = async(static function (Group $group) use (&$events) {
            $group->task(static function () use (&$events) {
                checkpoint();
                $events[] = 'child finished';
            });
            $events[] = 'body finished';

            return 42;
        });

        Assert::same($result, 42);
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

    public function parentCanRecoverWhenAlreadyAwaitingTheChild(): void
    {
        $failure = new \DomainException();
        $result = async(static function (Group $group) use ($failure) {
            $child = $group->task(static fn() => throw $failure);

            try {
                return $child->await();
            } catch (\DomainException $caught) {
                return $caught;
            }
        });

        Assert::same($result, $failure);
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
            $child = $group->task(static fn() => throw $failure);

            try {
                checkpoint();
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

    public function siblingAwaitLeavesFailureForTheParent(): void
    {
        $failure = new \DomainException();

        try {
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
        } catch (\DomainException $caught) {
            Assert::same($caught, $failure);

            return;
        }

        Assert::fail('The parent must report the child failure.');
    }
}
