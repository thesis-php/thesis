<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Cancelled;
use Thesis\AsyncX\Group;
use Thesis\AsyncX\TaskCancelled;
use function Thesis\AsyncX\delay;
use function Thesis\AsyncX\task;
use function Thesis\Time\sec;

#[Test]
final class SuspensionTest
{
    public function mainRunsTheLoopUntilItsSuspensionIsResumed(): void
    {
        $wait = new Suspension();
        $events = [];
        LOOP->queue(static function () use ($wait, &$events) {
            $events[] = 'resume';
            $wait->resume();
            LOOP->queue(static function () use (&$events) {
                $events[] = 'next tick';
            });
        });

        $wait->suspend();
        $wait->suspend();
        Assert::same($events, ['resume']);

        task(static fn() => null)->await();
        Assert::same($events, ['resume', 'next tick']);
    }

    public function mainAwaitReturnsInTheTickItsTaskCompletes(): void
    {
        $ran = false;
        task(static function () use (&$ran) {
            LOOP->queue(static function () use (&$ran) {
                $ran = true;
            });
        })->await();

        $ranAtReturn = $ran;
        task(static fn() => null)->await();
        Assert::same([$ranAtReturn, $ran], [false, true]);
    }

    public function awaitRegistersTheCallerUntilItsChildFinishes(): void
    {
        $active = new \ReflectionProperty(Task::class, 'suspension');
        task(static function (Group $caller) use ($active) {
            task(static function (Group $child) use ($active, $caller) {
                Assert::true($active->getValue($caller) instanceof Suspension);
                Assert::same($active->getValue($child), null);
            })->await();

            Assert::same($active->getValue($caller), null);
        })->await();
    }

    public function cancelledWaitSkipsSubscription(): void
    {
        $subscribed = false;
        $worker = task(static function () use (&$subscribed) {
            try {
                delay(sec(5));
            } catch (Cancelled) {
                Task::wait(static function () use (&$subscribed) {
                    $subscribed = true;
                });
            }
        });
        task($worker->cancel(...));

        try {
            $worker->await();
        } catch (TaskCancelled) {
            Assert::false($subscribed);

            return;
        }

        Assert::fail('Expected task cancellation.');
    }

    public function immediateWakeReturnsWithoutDrivingTheLoop(): void
    {
        $ran = false;
        LOOP->queue(static function () use (&$ran) {
            $ran = true;
        });
        Task::wait(static function (Suspension $wait) {
            $wait->resume();
            $wait->suspend();
        });

        $ranAtReturn = $ran;
        task(static fn() => null)->await();
        Assert::same([$ranAtReturn, $ran], [false, true]);
    }

    public function foreignFiberWaitLeavesTheParentWaitRegistered(): void
    {
        $active = new \ReflectionProperty(Task::class, 'suspension');
        task(static function (Group $parent) use ($active) {
            task(static function () use ($parent, $active) {
                $original = $active->getValue($parent);
                $fiber = new \Fiber(static fn() => delay(sec(5)));
                $fiber->start();

                try {
                    Assert::instanceOf($original, Suspension::class);
                    Assert::same($active->getValue($parent), $original);
                } finally {
                    $fiber->resume();
                }
            })->await();
        })->await();
    }

    public function taskClearsItsSuspensionWhenInterrupted(): void
    {
        $active = new \ReflectionProperty(Task::class, 'suspension');
        task(static function (Group $owner) use ($active) {
            $fiber = \Fiber::getCurrent() ?? throw new \LogicException();
            LOOP->queue(static function () use ($active, $owner, $fiber) {
                Assert::true($active->getValue($owner) instanceof Suspension);
                $fiber->throw(new \DomainException());
            });
            unset($fiber);

            try {
                delay(sec(5));
            } catch (\DomainException) {
                Assert::same($active->getValue($owner), null);
            }
        })->await();
    }

    public function oldCallbackCannotResumeTheNextWait(): void
    {
        /** @var \SplQueue<Suspension> $waiters */
        $waiters = new \SplQueue();
        $fiber = new \Fiber(static function () use ($waiters) {
            for ($i = 0; $i < 2; ++$i) {
                $waiter = new Suspension();
                $waiters->enqueue($waiter);
                $waiter->suspend();
            }
        });

        $fiber->start();
        $first = $waiters->dequeue();
        $first->resume();
        $first->resume();
        Assert::true($waiters->isEmpty());

        task(static fn() => null)->await();
        $first->resume();
        Assert::true($fiber->isSuspended());

        $waiters->dequeue()->resume();
        task(static fn() => null)->await();
        Assert::true($fiber->isTerminated());
    }
}
