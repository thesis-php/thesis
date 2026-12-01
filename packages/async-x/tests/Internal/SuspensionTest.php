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
use function Thesis\AsyncX\Tests\thrown;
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
                    $scope = scope();
                    $suspension = new Suspension();
                    $readers[$suspension] = null;

                    try {
                        $scope->waitFor($suspension);
                    } finally {
                        unset($readers[$suspension]);
                    }
                }

                return $messages->dequeue();
            };

            $first = $scope->task($receive);
            $second = $scope->task($receive);
            checkpoint();
            Assert::count($readers, 2);

            $first->cancel();
            $messages->enqueue('hello');

            foreach ($readers as $suspension) {
                $suspension->wake();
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
        Loop::get()->queue(static function () use ($suspension, &$events) {
            $events[] = 'wake';
            $suspension->wake();
            Loop::get()->queue(static function () use (&$events) {
                $events[] = 'next tick';
            });
        });

        $suspension->suspend();
        $suspension->suspend();
        Assert::same($events, ['wake']);

        async(static fn() => null);
        Assert::same($events, ['wake', 'next tick']);
    }

    public function nativeSuspendFailureBelongsOnlyToTheForceClosedWait(): void
    {
        $original = new Suspension();
        $error = null;
        $fiber = new \Fiber(static function () use ($original, &$error) {
            try {
                \Fiber::suspend();
            } finally {
                $error = thrown($original->suspend(...));
            }
        });
        $fiber->start();
        unset($fiber);

        Assert::instanceOf($error, \FiberError::class);
        Assert::true($original->failedWith($error));

        $next = new Suspension();
        $waiter = new \Fiber($next->suspend(...));
        $waiter->start();
        Assert::same(thrown(static fn() => $waiter->throw($error)), $error);
        Assert::false($next->failedWith($error));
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
            Loop::get()->queue(static function () use (&$ran) {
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

    public function cancelledTaskCannotContinuePastACheckpoint(): void
    {
        async(static function (Group $scope) {
            $continued = false;
            $worker = $scope->task(static function () use (&$continued) {
                try {
                    delay(sec(5));
                } catch (Cancelled) {
                    checkpoint();
                    $continued = true;
                }
            });
            $scope->task($worker->cancel(...));

            try {
                $worker->await();
            } catch (TaskCancelled) {
                Assert::false($continued);

                return;
            }

            Assert::fail('Expected task cancellation.');
        });
    }

    public function immediateWakeReturnsWithoutDrivingTheLoop(): void
    {
        $ran = false;
        Loop::get()->queue(static function () use (&$ran) {
            $ran = true;
        });
        $suspension = new Suspension();
        $suspension->wake();
        $suspension->suspend();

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
            Loop::get()->queue(static function () use ($active, $owner, $fiber) {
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
        /** @var \SplQueue<Suspension> $suspensions */
        $suspensions = new \SplQueue();
        $fiber = new \Fiber(static function () use ($suspensions) {
            for ($i = 0; $i < 2; ++$i) {
                $suspension = new Suspension();
                $suspensions->enqueue($suspension);
                $suspension->suspend();
            }
        });

        $fiber->start();
        $firstSuspension = $suspensions->dequeue();
        $firstSuspension->wake();
        $firstSuspension->wake();
        Assert::true($suspensions->isEmpty());

        async(static fn() => null);
        $firstSuspension->wake();
        Assert::true($fiber->isSuspended());

        $suspensions->dequeue()->wake();
        async(static fn() => null);
        Assert::true($fiber->isTerminated());
    }
}
