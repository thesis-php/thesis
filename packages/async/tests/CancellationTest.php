<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use function Thesis\Async\Tests\thrown;
use function Thesis\Time\ms;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class CancellationTest
{
    public function cancellingOneTaskLeavesItsSiblingsAndOwnerActive(): void
    {
        async(static function (Group $group) {
            $cancelled = $group->task(static fn() => Assert::fail('Cancelled task started.'));
            $sibling = $group->task(static fn() => 42);
            $cancelled->cancel();
            checkpoint();

            Assert::same($sibling->await(), 42);
            Assert::instanceOf(thrown($cancelled->await(...)), TaskCancelled::class);
            Assert::same($group->task(static fn() => 43)->await(), 43);
        });
    }

    public function cancelledSubtreeFinishesCleanupBeforeAwaitReturns(): void
    {
        $events = [];
        async(static function (Group $group) use (&$events) {
            /** @var Deferred<null> */
            $started = new Deferred();
            $branch = $group->task(static function (Group $group) use (&$events, $started) {
                $group->task(static function () use (&$events, $started) {
                    try {
                        $started->complete(null);
                        checkpoint();
                        $events[] = 'elapsed';
                    } finally {
                        $events[] = 'closed';
                    }
                });
            });

            $started->await();

            $branch->cancel();
            $branch->cancel();

            try {
                $branch->await();
            } catch (TaskCancelled) {
                $events[] = 'joined';
            }
        });

        Assert::same($events, ['closed', 'joined']);
    }

    public function cancelledParentWaitsForChildCleanupBeforeClosingConnection(): void
    {
        async(static function (Group $scope) {
            /** @var Deferred<null> */
            $started = new Deferred();
            $events = [];
            $parent = $scope->task(static function (Group $group) use ($started, &$events) {
                $child = $group->task(static function () use ($started, &$events) {
                    try {
                        $started->complete(null);
                        checkpoint();
                    } finally {
                        shield(static fn() => delay(ZERO_DURATION));
                        $events[] = 'child released resource';
                    }
                });

                try {
                    $child->await();
                } finally {
                    try {
                        shield($child->await(...));
                    } catch (TaskCancelled) {
                        $events[] = 'child joined';
                    } finally {
                        $events[] = 'parent closed connection';

                        try {
                            $child->await();
                        } catch (Cancelled) {
                            $events[] = 'parent still cancelled';
                        }
                    }
                }
            });

            $started->await();

            $parent->cancel();

            try {
                $parent->await();
            } catch (TaskCancelled) {
                $events[] = 'parent joined';
            }

            Assert::same($events, [
                'child released resource',
                'child joined',
                'parent closed connection',
                'parent still cancelled',
                'parent joined',
            ]);
        });
    }

    public function cancellationDuringNestedShieldWaitsForTimer(): void
    {
        async(static function (Group $scope) {
            /** @var Deferred<null> */
            $started = new Deferred();
            $task = $scope->task(static function () use ($started) {
                $result = shield(static function () use ($started) {
                    shield(static function () use ($started) {
                        $started->complete(null);
                        $before = hrtime(true);
                        delay(ms(20));
                        Assert::true(hrtime(true) - $before >= 20_000_000);
                    });
                    delay(ZERO_DURATION);

                    return 42;
                });
                Assert::same($result, 42);

                Assert::instanceOf(thrown(static fn() => delay(ZERO_DURATION)), Cancelled::class);
            });

            $started->await();

            $task->cancel();

            Expect::exception(TaskCancelled::class);
            $task->await();
        });
    }

    public function cancelledWaiterLeavesTargetAlone(): void
    {
        $events = [];
        async(static function (Group $group) use (&$events) {
            $target = $group->task(static function () {
                delay(ZERO_DURATION);

                return 42;
            });
            $waiter = $group->task(static function () use ($target, &$events) {
                try {
                    $target->await();
                } catch (Cancelled) {
                    $events[] = 'cancelled';
                }
            });
            $group->task($waiter->cancel(...));
            Assert::instanceOf(thrown($waiter->await(...)), TaskCancelled::class);
            $events[] = $target->await();
        });

        Assert::same($events, ['cancelled', 42]);
    }

    public function cancellationWinsAfterTheResultIsQueued(): void
    {
        $events = [];

        async(static function (Group $root) use (&$events) {
            $target = $root->task(static function () use (&$waiter, $root) {
                delay(ZERO_DURATION);
                /** @var Task $waiter Assigned before the loop starts the target. */
                $root->task($waiter->cancel(...));

                return 42;
            });

            $waiter = $root->task(static function () use ($target, &$events) {
                try {
                    $events[] = $target->await();
                } catch (Cancelled) {
                    $events[] = 'cancelled';
                }

                try {
                    $target->await();
                } catch (Cancelled) {
                    $events[] = 'still cancelled';
                }
            });
        });

        Assert::same($events, ['cancelled', 'still cancelled']);
    }

    public function cancelBeforeStartSkipsBody(): void
    {
        async(static function (Group $scope) {
            $task = $scope->task(static fn() => Assert::fail('Cancelled task started.'));
            $task->cancel();

            Assert::instanceOf(thrown($task->await(...)), TaskCancelled::class);
        });
    }

    public function cancelledOwnerRejectsBothWaysOfStartingAChild(): void
    {
        $errors = [];
        async(static function (Group $group) use (&$errors) {
            $parent = $group->task(static function (Group $group) use (&$errors) {
                try {
                    checkpoint();
                } catch (Cancelled $cause) {
                    foreach ([async(...), $group->task(...)] as $start) {
                        try {
                            $start(static fn() => Assert::fail('The child must not start.'));
                        } catch (Cancelled $caught) {
                            $errors[] = $caught === $cause;
                        }
                    }
                }
            });
            $group->task($parent->cancel(...));
        });

        Assert::same($errors, [true, true]);
    }

    public function otherTaskCannotStartAChildInACancelledGroup(): void
    {
        async(static function (Group $group) {
            /** @var Deferred<Group> */
            $started = new Deferred();
            $owner = $group->task(static function (Group $group) use ($started) {
                $started->complete($group);
                checkpoint();
            });

            $group->task(static function () use ($started, $owner) {
                $other = $started->await();
                $owner->cancel();
                $error = thrown(static fn() => $other->task(static fn() => null));
                Assert::instanceOf($error, TaskCancelled::class);
                $cause = $error->getPrevious();
                Assert::instanceOf($cause, Cancelled::class);
                Assert::same($cause->getMessage(), 'The task is cancelled.');
            });
        });
    }

    public function cleanupFailureReachesParent(): void
    {
        $failure = new \RuntimeException();

        Expect::exception($failure, same: true);
        async(static function (Group $group) use ($failure) {
            $child = $group->task(static function () use ($failure) {
                try {
                    checkpoint();
                } finally {
                    throw $failure;
                }
            });
            $group->task($child->cancel(...));
        });
    }
}
