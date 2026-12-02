<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class CancellationTest
{
    public function cancelledSubtreeFinishesCleanupBeforeAwaitReturns(): void
    {
        $events = [];
        async(static function (Group $group) use (&$events) {
            $branch = $group->task(static function (Group $group) use (&$events) {
                $group->task(static function () use (&$events) {
                    try {
                        $events[] = 'started';
                        delay(sec(2));
                        $events[] = 'elapsed';
                    } finally {
                        $events[] = 'closed';
                    }
                });
            });

            while ($events === []) {
                delay(ZERO_DURATION);
            }

            $branch->cancel();
            $branch->cancel();

            try {
                $branch->await();
            } catch (TaskCancelled) {
                $events[] = 'joined';
            }
        });

        Assert::same($events, ['started', 'closed', 'joined']);
    }

    public function cancelledParentWaitsForChildCleanupBeforeClosingConnection(): void
    {
        async(static function (Group $scope) {
            $started = false;
            $events = [];
            $parent = $scope->task(static function (Group $group) use (&$started, &$events) {
                $child = $group->task(static function () use (&$started, &$events) {
                    try {
                        $started = true;
                        delay(sec(2));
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

            while (!$started) {
                delay(ZERO_DURATION);
            }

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
            $started = false;
            $task = $scope->task(static function () use (&$started) {
                $result = shield(static function () use (&$started) {
                    shield(static function () use (&$started) {
                        $started = true;
                        $before = hrtime(true);
                        delay(ms(20));
                        Assert::true(hrtime(true) - $before >= 20_000_000);
                    });
                    delay(ZERO_DURATION);

                    return 42;
                });
                Assert::same($result, 42);

                try {
                    delay(ZERO_DURATION);
                } catch (Cancelled) {
                    return;
                }

                Assert::fail('Expected cancellation after the outer shield.');
            });

            while (!$started) {
                delay(ZERO_DURATION);
            }

            $task->cancel();

            try {
                $task->await();
            } catch (TaskCancelled) {
                return;
            }

            Assert::fail('Expected task cancellation.');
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
            $called = false;
            $task = $scope->task(static function () use (&$called) {
                $called = true;
            });
            $task->cancel();

            try {
                $task->await();
            } catch (TaskCancelled) {
                Assert::false($called);

                return;
            }

            Assert::fail('Expected task cancellation.');
        });
    }

    public function cancelledOwnerRejectsBothWaysOfStartingAChild(): void
    {
        $errors = [];
        async(static function (Group $group) use (&$errors) {
            $parent = $group->task(static function (Group $group) use (&$errors) {
                try {
                    delay(sec(2));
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
            /** @var \SplQueue<Group> $groups */
            $groups = new \SplQueue();
            $owner = $group->task(static function (Group $group) use ($groups) {
                $groups->enqueue($group);
                delay(sec(2));
            });

            $group->task(static function () use ($owner, $groups) {
                $owner->cancel();

                try {
                    $groups->dequeue()->task(static fn() => null);
                } catch (TaskCancelled $caught) {
                    Assert::true($caught->getPrevious() instanceof Cancelled);

                    return;
                }

                Assert::fail('The cancelled group accepted a child.');
            });
        });
    }

    public function cleanupFailureReachesParent(): void
    {
        $failure = new \RuntimeException();

        try {
            async(static function (Group $group) use ($failure) {
                $child = $group->task(static function () use ($failure) {
                    try {
                        delay(sec(2));
                    } finally {
                        throw $failure;
                    }
                });
                $group->task($child->cancel(...));
            });
        } catch (\RuntimeException $caught) {
            Assert::same($caught, $failure);

            return;
        }

        Assert::fail('Expected the cleanup failure.');
    }
}
