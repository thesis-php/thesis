<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO;

#[Test]
final class CancellationTest
{
    public function cancelledSubtreeFinishesCleanupBeforeAwaitReturns(): void
    {
        $events = [];
        task(static function () use (&$events) {
            $branch = task(static function () use (&$events) {
                task(static function () use (&$events) {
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
                delay(ZERO);
            }

            $branch->cancel();
            $branch->cancel();

            try {
                $branch->await();
            } catch (TaskCancelled) {
                $events[] = 'joined';
            }
        })->await();

        Assert::same($events, ['started', 'closed', 'joined']);
    }

    public function cancelledWaiterLeavesTargetAlone(): void
    {
        $events = [];
        task(static function () use (&$events) {
            $target = task(static function () {
                delay(ZERO);

                return 42;
            });
            $waiter = task(static function () use ($target, &$events) {
                try {
                    $target->await();
                } catch (Cancelled) {
                    $events[] = 'cancelled';
                }
            });
            task($waiter->cancel(...));
            $events[] = $target->await();
        })->await();

        Assert::same($events, ['cancelled', 42]);
    }

    public function cancellationWinsAfterTheResultIsQueued(): void
    {
        $events = [];

        task(static function (Group $root) use (&$events) {
            $target = task(static function () use (&$waiter, $root) {
                delay(ZERO);
                /** @var Task $waiter Assigned before the loop starts the target. */
                $root->task($waiter->cancel(...));

                return 42;
            });

            $waiter = task(static function () use ($target, &$events) {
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
        })->await();

        Assert::same($events, ['cancelled', 'still cancelled']);
    }

    public function cancelBeforeStartSkipsBody(): void
    {
        $called = false;
        $task = task(static function () use (&$called) {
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
    }

    public function cancelledOwnerRejectsBothWaysOfStartingAChild(): void
    {
        $errors = [];
        task(static function () use (&$errors) {
            $parent = task(static function (Group $group) use (&$errors) {
                try {
                    delay(sec(2));
                } catch (Cancelled $cause) {
                    foreach ([task(...), $group->task(...)] as $start) {
                        try {
                            $start(static fn() => Assert::fail('The child must not start.'));
                        } catch (Cancelled $caught) {
                            $errors[] = $caught === $cause;
                        }
                    }
                }
            });
            task($parent->cancel(...));
        })->await();

        Assert::same($errors, [true, true]);
    }

    public function otherTaskCannotStartAChildInACancelledGroup(): void
    {
        task(static function () {
            /** @var \SplQueue<Group> $groups */
            $groups = new \SplQueue();
            $owner = task(static function (Group $group) use ($groups) {
                $groups->enqueue($group);
                delay(sec(2));
            });

            task(static function () use ($owner, $groups) {
                $owner->cancel();

                try {
                    $groups->dequeue()->task(static fn() => null);
                } catch (TaskCancelled $caught) {
                    Assert::true($caught->getPrevious() instanceof Cancelled);

                    return;
                }

                Assert::fail('The cancelled group accepted a child.');
            });
        })->await();
    }

    public function cleanupFailureReachesParent(): void
    {
        $failure = new \RuntimeException();

        try {
            task(static function () use ($failure) {
                $child = task(static function () use ($failure) {
                    try {
                        delay(sec(2));
                    } finally {
                        throw $failure;
                    }
                });
                task($child->cancel(...));
            })->await();
        } catch (\RuntimeException $caught) {
            Assert::same($caught, $failure);

            return;
        }

        Assert::fail('Expected the cleanup failure.');
    }
}
