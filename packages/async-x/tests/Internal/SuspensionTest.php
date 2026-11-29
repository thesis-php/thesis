<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\AsyncX\Cancelled;
use Thesis\AsyncX\Group;
use Thesis\AsyncX\TaskCancelled;
use function Thesis\AsyncX\checkpoint;
use function Thesis\AsyncX\delay;
use function Thesis\AsyncX\task;
use function Thesis\Time\sec;

#[Test]
final class SuspensionTest
{
    public function aCancelledReaderLeavesTheQueuedMessageForTheOtherReader(): void
    {
        /** @var \SplObjectStorage<Suspension, null> $readers */
        $readers = new \SplObjectStorage();
        /** @var \SplQueue<string> $messages */
        $messages = new \SplQueue();
        $receive = static function () use ($readers, $messages) {
            while ($messages->isEmpty()) {
                Task::wait(static function (Suspension $wait) use ($readers) {
                    $readers[$wait] = null;

                    try {
                        $wait->suspend();
                    } finally {
                        unset($readers[$wait]);
                    }
                });
            }

            return $messages->dequeue();
        };

        $first = task($receive);
        $second = task($receive);
        checkpoint();
        Assert::count($readers, 2);

        $first->cancel();
        $messages->enqueue('hello');

        foreach ($readers as $reader) {
            $reader->resume();
        }

        Assert::same($second->await(), 'hello');
        Assert::count($readers, 0);
        Assert::true($messages->isEmpty());
        Expect::exception(TaskCancelled::class);
        $first->await();
    }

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

    public function mainFailsWhenNothingCanWakeItsSuspension(): void
    {
        Expect::exception(\LogicException::class);
        new Suspension()->suspend();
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
                $target = task(static fn() => null);
                $fiber = new \Fiber($target->await(...));
                $fiber->start();

                Assert::instanceOf($original, Suspension::class);
                Assert::same($active->getValue($parent), $original);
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
