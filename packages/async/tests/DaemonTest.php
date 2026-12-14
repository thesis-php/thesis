<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class DaemonTest
{
    public function ownerKeepsDaemonUntilLastTaskFinishesAndWaitsForCleanup(): void
    {
        $events = [];
        async(static function (Group $group) use (&$events) {
            $group->daemon(static function () use (&$events) {
                try {
                    delay(sec(2));
                    Assert::fail('Expected daemon cancellation.');
                } finally {
                    shield(static fn() => delay(ZERO_DURATION));
                    $events[] = 'daemon stopped';
                }
            });
            $group->task(static function () use (&$events) {
                delay(ZERO_DURATION);
                $events[] = 'child finished';
            });
            $events[] = 'body finished';
        });
        $events[] = 'owner joined';

        Assert::same($events, ['body finished', 'child finished', 'daemon stopped', 'owner joined']);
    }

    public function cancelChildrenLeavesTheOwnerActiveAndJoinsCleanup(): void
    {
        $cleaned = 0;
        $work = static function () use (&$cleaned) {
            try {
                checkpoint();
                Assert::fail('Child completed before cancellation.');
            } finally {
                ++$cleaned;
            }
        };
        async(static function (Group $owner) use ($work) {
            $owner->task($work);
            $owner->daemon($work);
            checkpoint();
            $owner->cancelChildren();
            $owner->cancelChildren();
            checkpoint();
            Assert::same($owner->task(static fn() => 42)->await(), 42);
        });

        Assert::same($cleaned, 2);
    }

    public function anAwaitedDaemonFailureStillCancelsItsOwner(): void
    {
        $failure = new \DomainException();
        $run = static function (Group $owner) use ($failure) {
            $daemon = $owner->daemon(static fn() => throw $failure);
            Assert::same(Tests\thrown(static fn() => shield($daemon->await(...))), $failure);
            Assert::instanceOf(Tests\thrown(throwIfCancelled(...)), Cancelled::class);
        };

        Assert::same(Tests\thrown(static fn() => async($run)), $failure);
    }

    public function laterTasksAndDaemonsRunUntilTheNextCancellation(): void
    {
        async(static function (Group $owner) {
            $owner->cancelChildren();
            $first = $owner->task(static fn() => 1);
            $owner->cancelChildren();
            Assert::instanceOf(Tests\thrown($first->await(...)), TaskCancelled::class);

            foreach ([$owner->task(...), $owner->daemon(...)] as $start) {
                Assert::same($start(static fn() => 42)->await(), 42);
                $child = $start(static fn() => 2);
                $owner->cancelChildren();
                Assert::instanceOf(Tests\thrown($child->await(...)), TaskCancelled::class);
            }
        });
    }

    public function ownerShutdownCancelsDaemonsAddedAfterCancelChildren(): void
    {
        $daemon = async(static function (Group $owner) {
            $owner->daemon(static fn() => 1);
            $owner->cancelChildren();

            return $owner->daemon(static fn() => 2);
        });

        Expect::exception(TaskCancelled::class);
        $daemon->await();
    }

    public function explicitOwnerKeepsDaemonAfterCallerFinishes(): void
    {
        async(static function (Group $owner) {
            $daemon = $owner->task(static fn() => $owner->daemon(static function () {
                delay(ZERO_DURATION);

                return 42;
            }))->await();

            Assert::same($daemon->await(), 42);
        });
    }

    public function daemonCancelledBeforeStartSkipsBody(): void
    {
        $daemon = async(static fn(Group $group) => $group->daemon(static fn() => Assert::fail('Daemon started.')));

        Expect::exception(TaskCancelled::class);
        $daemon->await();
    }

    public function ownerReportsDaemonCleanupFailure(): void
    {
        Expect::exception(\DomainException::class)->withMessage('cleanup failed');
        async(static function (Group $group) {
            $group->daemon(static function () {
                try {
                    delay(sec(2));
                } finally {
                    throw new \DomainException('cleanup failed');
                }
            });
            delay(ZERO_DURATION);
        });
    }

    public function stoppingOwnerRejectsNewChildren(): void
    {
        $rejected = [];
        async(static function (Group $owner) use (&$rejected) {
            $owner->daemon(static function () use ($owner, &$rejected) {
                try {
                    delay(sec(2));
                } finally {
                    foreach ([$owner->task(...), $owner->daemon(...)] as $start) {
                        try {
                            $start(static fn() => Assert::fail('Child started during shutdown.'));
                        } catch (\LogicException) {
                            $rejected[] = true;
                        }
                    }
                }
            });
            delay(ZERO_DURATION);
        });

        Assert::same($rejected, [true, true]);
    }
}
