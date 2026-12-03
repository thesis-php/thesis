<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Test;
use function Thesis\Async\Tests\thrown;
use function Thesis\Time\sec;

#[Test]
final class OnceTest
{
    public function aCancelledCallerCannotStartInitialization(): void
    {
        $calls = 0;
        $once = new Once(static function () use (&$calls) {
            return ++$calls;
        });
        Tests\assertGroupCancelled(static function (Group $group) use ($once) {
            $group->task(static function () use ($once) {
                try {
                    checkpoint();
                } finally {
                    $once->await();
                }
            });
            checkpoint();
            $group->cancelChildren();
        });
        Assert::same($calls, 0);
        Assert::same($once->await(), 1);
    }

    public function waitingCallersShareOneRetry(): void
    {
        $calls = 0;
        $once = new Once(static function () use (&$calls) {
            if (++$calls === 1) {
                delay(sec(10));
            }

            delay(sec(1));

            return new \stdClass();
        }, retryOnCancel: true);

        virtualTime(static fn() => async(static function (Group $group) use ($once) {
            $owner = $group->task($once->await(...));
            delay(sec(1));
            $first = $group->task($once->await(...));
            $second = $group->task($once->await(...));
            delay(sec(1));
            $owner->cancel();
            Assert::instanceOf(thrown($owner->await(...)), TaskCancelled::class);

            Assert::same($first->await(), $second->await());
            Assert::same($once->await(), $first->await());
        }));
        Assert::same($calls, 2);
    }

    public function waiterCancelledAfterWakeLeavesRetryForALaterCaller(): void
    {
        $calls = 0;
        $cause = new Cancelled();
        $once = new Once(static function () use (&$calls, $cause) {
            if (++$calls === 1) {
                delay(sec(1));

                throw $cause;
            }

            return 'ready';
        }, retryOnCancel: true);

        virtualTime(static fn() => async(static function (Group $group) use ($once, $cause) {
            $waiter = $group->task($once->await(...));
            Assert::same(thrown($once->await(...)), $cause);
            $waiter->cancel();
            Assert::instanceOf(thrown($waiter->await(...)), TaskCancelled::class);
        }));

        Assert::same($calls, 1);
        Assert::same($once->await(), 'ready');
        Assert::same($calls, 2);
    }

    public function sharesCancellationAndCachesNestedFailure(): void
    {
        $cause = new Cancelled();
        $inner = new Once(static function () use ($cause) {
            delay(sec(1));

            throw $cause;
        });

        virtualTime(static fn() => async(static function (Group $group) use ($cause, $inner) {
            $waiter = $group->task(static fn() => thrown($inner->await(...)));
            Assert::same(thrown($inner->await(...)), $cause);
            $failure = $waiter->await();
            Assert::instanceOf($failure, OnceCancelled::class);
            Assert::same($failure->getPrevious(), $cause);
            Assert::same(thrown($inner->await(...)), $failure);

            $calls = 0;
            $outer = new Once(static function () use ($inner, &$calls) {
                ++$calls;

                $inner->await();
            }, retryOnCancel: true);
            Assert::same(thrown($outer->await(...)), $failure);
            Assert::same(thrown($outer->await(...)), $failure);
            Assert::same($calls, 1);
        }));
    }

    public function cachedValueChecksCancellationAndRespectsShield(): void
    {
        $once = new Once(static fn() => 'ready');
        Assert::same($once->await(), 'ready');

        virtualTime(static fn() => async(static function (Group $group) use ($once) {
            $task = $group->task(static function () use ($once) {
                try {
                    delay(sec(10));
                } finally {
                    Assert::instanceOf(thrown($once->await(...)), Cancelled::class);
                    Assert::same(shield($once->await(...)), 'ready');
                }
            });
            delay(sec(1));
            $task->cancel();
            Assert::instanceOf(thrown($task->await(...)), TaskCancelled::class);
        }));
    }

    public function cancelledWaiterLeavesOwnerAndCachedNullAlone(): void
    {
        $calls = 0;
        $once = new Once(static function () use (&$calls) {
            ++$calls;
            delay(sec(5));

            return null;
        }, retryOnCancel: true);

        virtualTime(static fn() => async(static function (Group $group) use ($once) {
            $owner = $group->task($once->await(...));
            delay(sec(1));
            Assert::instanceOf(thrown(static fn() => timeout(sec(1), $once->await(...))), TimedOut::class);
            Assert::null($owner->await());
            Assert::null($once->await());
        }));
        Assert::same($calls, 1);
    }
}
