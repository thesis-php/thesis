<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use const Thesis\AsyncX\Internal\LOOP;
use const Thesis\Time\ZERO;

#[Test]
final class InterruptedWaitTest
{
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
        $target = task(static fn() => 42);
        $fiber = new \Fiber($target->await(...));
        $fiber->start();
        $fiber->resume();
        $stillWaiting = $fiber->isSuspended();

        $target->await();
        checkpoint();

        Assert::true($stillWaiting);
        Assert::same($fiber->getReturn(), 42);
    }

    public function interruptedTimerCannotWakeTheNextWait(): void
    {
        $fiber = new \Fiber(static function () {
            try {
                delay(ZERO);
            } catch (\DomainException) {
                \Fiber::suspend();
            }
        });
        $fiber->start();
        $fiber->throw(new \DomainException());
        delay(ZERO);
        Assert::true($fiber->isSuspended());
    }

    public function completionAlreadyQueuedCannotWakeTheNextWait(): void
    {
        $fiber = new \Fiber(static function (Task $task) {
            try {
                $task->await();
            } catch (\DomainException) {
                \Fiber::suspend();
            }
        });
        $target = task(static function () use ($fiber) {
            LOOP->queue(static function () use ($fiber) {
                $fiber->throw(new \DomainException());
            });
        });
        $fiber->start($target);
        delay(ZERO);
        task(static fn() => null)->await();

        Assert::true($fiber->isSuspended());
    }
}
