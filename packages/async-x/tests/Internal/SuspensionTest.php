<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\AsyncX\Cancelled;
use Thesis\AsyncX\Group;
use Thesis\AsyncX\TaskCancelled;
use function Thesis\AsyncX\async;
use function Thesis\AsyncX\checkpoint;
use function Thesis\AsyncX\delay;
use function Thesis\Time\sec;

#[Test]
final class SuspensionTest
{
    public function aCancelledReaderLeavesTheQueuedMessageForTheOtherReader(): void
    {
        async(static function (Group $scope) {
            /** @var \SplObjectStorage<Suspension, null> $readers */
            $readers = new \SplObjectStorage();
            /** @var \SplQueue<string> $messages */
            $messages = new \SplQueue();
            $receive = static function () use ($readers, $messages) {
                while ($messages->isEmpty()) {
                    Task::wait(static function (Suspension $suspension) use ($readers) {
                        $readers[$suspension] = null;

                        try {
                            $suspension->suspend();
                        } finally {
                            unset($readers[$suspension]);
                        }
                    });
                }

                return $messages->dequeue();
            };

            $first = $scope->task($receive);
            $second = $scope->task($receive);
            checkpoint();
            Assert::count($readers, 2);

            $first->cancel();
            $messages->enqueue('hello');

            foreach ($readers as $reader) {
                $reader->wake();
            }

            Assert::same($second->await(), 'hello');
            Assert::count($readers, 0);
            Assert::true($messages->isEmpty());
            Expect::exception(TaskCancelled::class);
            $first->await();
        });
    }

    public function mainRunsTheLoopUntilItsSuspensionWakes(): void
    {
        $suspension = new Suspension();
        $events = [];
        LOOP->queue(static function () use ($suspension, &$events) {
            $events[] = 'wake';
            $suspension->wake();
            LOOP->queue(static function () use (&$events) {
                $events[] = 'next tick';
            });
        });

        $suspension->suspend();
        $suspension->suspend();
        Assert::same($events, ['wake']);

        async(static fn() => null);
        Assert::same($events, ['wake', 'next tick']);
    }

    public function mainFailsWhenNothingCanWakeItsSuspension(): void
    {
        Expect::exception(\LogicException::class);
        new Suspension()->suspend();
    }

    public function mainAsyncReturnsInTheTickItsGroupCompletes(): void
    {
        $ran = false;
        async(static function () use (&$ran) {
            LOOP->queue(static function () use (&$ran) {
                $ran = true;
            });
        });

        $ranAtReturn = $ran;
        async(static fn() => null);
        Assert::same([$ranAtReturn, $ran], [false, true]);
    }

    public function awaitRegistersTheCallerUntilItsChildFinishes(): void
    {
        $active = new \ReflectionProperty(Task::class, 'suspension');
        async(static function (Group $caller) use ($active) {
            $caller->task(static function (Group $child) use ($active, $caller) {
                Assert::true($active->getValue($caller) instanceof Suspension);
                Assert::same($active->getValue($child), null);
            })->await();

            Assert::same($active->getValue($caller), null);
        });
    }

    public function cancelledWaitSkipsSubscription(): void
    {
        async(static function (Group $scope) {
            $subscribed = false;
            $worker = $scope->task(static function () use (&$subscribed) {
                try {
                    delay(sec(5));
                } catch (Cancelled) {
                    Task::wait(static function () use (&$subscribed) {
                        $subscribed = true;
                    });
                }
            });
            $scope->task($worker->cancel(...));

            try {
                $worker->await();
            } catch (TaskCancelled) {
                Assert::false($subscribed);

                return;
            }

            Assert::fail('Expected task cancellation.');
        });
    }

    public function immediateWakeReturnsWithoutDrivingTheLoop(): void
    {
        $ran = false;
        LOOP->queue(static function () use (&$ran) {
            $ran = true;
        });
        Task::wait(static function (Suspension $suspension) {
            $suspension->wake();
            $suspension->suspend();
        });

        $ranAtReturn = $ran;
        async(static fn() => null);
        Assert::same([$ranAtReturn, $ran], [false, true]);
    }

    public function foreignFiberWaitLeavesTheParentWaitRegistered(): void
    {
        $active = new \ReflectionProperty(Task::class, 'suspension');
        async(static function (Group $parent) use ($active) {
            $parent->task(static function (Group $group) use ($parent, $active) {
                $original = $active->getValue($parent);
                $target = $group->task(static fn() => null);
                $fiber = new \Fiber($target->await(...));
                $fiber->start();

                Assert::instanceOf($original, Suspension::class);
                Assert::same($active->getValue($parent), $original);
            })->await();
        });
    }

    public function taskClearsItsSuspensionWhenInterrupted(): void
    {
        $active = new \ReflectionProperty(Task::class, 'suspension');
        async(static function (Group $owner) use ($active) {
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
        });
    }

    public function oldCallbackCannotWakeTheNextWait(): void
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
        $first->wake();
        $first->wake();
        Assert::true($waiters->isEmpty());

        async(static fn() => null);
        $first->wake();
        Assert::true($fiber->isSuspended());

        $waiters->dequeue()->wake();
        async(static fn() => null);
        Assert::true($fiber->isTerminated());
    }
}
