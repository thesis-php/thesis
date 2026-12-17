<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use function Thesis\Async\Tests\thrown;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class AsyncSettledTest
{
    public function returnsTheBodyValueAfterJoiningChildren(): void
    {
        $outcome = asyncSettled(static fn(Group $group) => $group->task(static fn() => 42));

        Assert::true($outcome->get()->isDone);
        Assert::same($outcome->get()->await(), 42);
    }

    public function capturesAnExceptionThrownByTheBodyEvenIfItLooksLikeCancellation(): void
    {
        $failure = new TaskCancelled();
        $outcome = asyncSettled(static fn() => throw $failure);

        Assert::same($outcome->error, $failure);
    }

    public function aChildFailureReplacesTheBodyValueAndLeavesTheCallerActive(): void
    {
        $failure = new \DomainException();
        $outcome = async(static fn() => asyncSettled(static function (Group $group) use ($failure) {
            $group->task(static fn() => throw $failure);

            return 42;
        }));

        Assert::same($outcome->error, $failure);
        Assert::null($outcome->value);
    }

    public function cancellingTheCallThrowsToTheActiveCaller(): void
    {
        async(static function (Group $owner) {
            $error = thrown(static fn() => asyncSettled($owner->cancelChildren(...)));
            Assert::instanceOf($error, TaskCancelled::class);
            throwIfCancelled();
        });
    }

    public function cancellingTheCallerInterruptsItsWait(): void
    {
        async(static function (Group $root) {
            $root->task(static function () use ($root) {
                $error = thrown(static fn() => asyncSettled($root->cancelChildren(...)));
                Assert::instanceOf($error, Cancelled::class);
            });
        });
    }

    public function aCancelledCallerLeavesTheCleanupFailureToItsGroup(): void
    {
        $failure = new \DomainException();
        Expect::exception($failure, same: true);
        async(static function (Group $root) use ($failure) {
            $root->task(static function () use ($root, $failure) {
                $body = static function () use ($root, $failure) {
                    $root->cancelChildren();

                    throw $failure;
                };

                Assert::instanceOf(thrown(static fn() => asyncSettled($body)), Cancelled::class);
            });
        });
    }

    public function aTimerFailureEscapesEvenWhenTheBodyFailedInTheSameTick(): void
    {
        $timer = new \DomainException();
        $cancel = onTimer(ZERO_DURATION, static fn() => throw $timer);

        try {
            Expect::exception($timer, same: true);
            asyncSettled(static fn() => throw new \DomainException());
        } finally {
            $cancel();
        }
    }

    public function aDeadlockInterruptsTheTopLevelWait(): void
    {
        Expect::exception(Deadlock::class);
        asyncSettled(static fn() => new Deferred()->await());
    }
}
