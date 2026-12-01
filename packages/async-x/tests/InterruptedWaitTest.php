<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Internal\Loop;
use Thesis\AsyncX\Internal\Suspension;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO;

#[Test]
final class InterruptedWaitTest
{
    public function interruptedAsyncJoinsCleanupBeforePropagatingTheError(): void
    {
        $events = [];
        $error = new \DomainException();
        $completionSuspension = new Suspension();
        $caller = new \Fiber(static function () use (&$events, $completionSuspension) {
            try {
                async(static function () use (&$events) {
                    try {
                        delay(sec(60));
                    } finally {
                        shield(checkpoint(...));
                        $events[] = 'cleaned';
                    }
                });
            } catch (\DomainException $caught) {
                $events[] = $caught;
            }

            $completionSuspension->wake();
        });

        $caller->start();
        checkpoint();
        $caller->throw($error);
        Assert::true($caller->isSuspended());
        $completionSuspension->suspend();
        Assert::true($caller->isTerminated());

        Assert::same($events, ['cleaned', $error]);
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

    public function resumingTheFiberEarlyStillWaitsForTheTaskResult(): void
    {
        async(static function (Group $scope) {
            $target = $scope->task(static fn() => 42);
            $fiber = new \Fiber($target->await(...));
            $fiber->start();
            $fiber->resume();
            $stillWaiting = $fiber->isSuspended();

            $target->await();
            checkpoint();

            Assert::true($stillWaiting);
            Assert::same($fiber->getReturn(), 42);
        });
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
        async(static function (Group $scope) {
            $fiber = new \Fiber(static function (Task $task) {
                try {
                    $task->await();
                } catch (\DomainException) {
                    \Fiber::suspend();
                }
            });
            $target = $scope->task(static function () use ($fiber) {
                Loop::get()->queue(static function () use ($fiber) {
                    $fiber->throw(new \DomainException());
                });
            });
            $fiber->start($target);
            delay(ZERO);
            async(static fn() => null);

            Assert::true($fiber->isSuspended());
        });
    }
}
