<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Cancelled;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use function Thesis\Async\async;
use function Thesis\Async\checkpoint;
use function Thesis\Async\delay;
use function Thesis\Time\sec;

#[Test]
final class SuspensionTest
{
    public function cancellationBetweenSelectingTheScopeAndRegisteringTheWaitDoesNotPark(): void
    {
        $checked = false;
        \Thesis\Async\Tests\assertGroupCancelled(static function (Group $root) use (&$checked) {
            $root->task(static function () use ($root, &$checked) {
                $scope = scope();
                $root->cancelChildren();

                try {
                    $scope->waitFor(new Suspension());
                } catch (Cancelled) {
                    $checked = true;
                }
            });
        });
        Assert::true($checked);
    }

    public function aTaskChecksCancellationAfterItsWaitHasBeenWoken(): void
    {
        $continued = false;
        \Thesis\Async\Tests\assertGroupCancelled(static function (Group $group) use (&$continued) {
            $wait = new Suspension();
            $task = $group->task(static function () use ($wait, &$continued) {
                $scope = scope();
                $scope->waitFor($wait);
                $continued = true;
            });
            checkpoint();
            $wait->wake();
            $task->cancel();
        });
        Assert::false($continued);
    }

    public function checkpointCompletionRejectsALaterWake(): void
    {
        $wait = new Suspension();
        $fiber = new \Fiber($wait->suspend(...));
        $fiber->start();
        $wait->resumeFiber();
        Assert::true($fiber->isTerminated());
        Assert::false($wait->wake());

        $ready = new Suspension();
        $ready->resumeFiber();
        Assert::false($ready->wake());
    }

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

            Assert::instanceOf(\Thesis\Async\Tests\thrown($first->await(...)), TaskCancelled::class);
            Assert::same($second->await(), 'hello');
            Assert::count($readers, 0);
            Assert::true($messages->isEmpty());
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

    public function cancelledTaskCannotContinuePastACheckpoint(): void
    {
        async(static function (Group $scope) {
            $worker = $scope->task(static function () {
                try {
                    delay(sec(5));
                } catch (Cancelled) {
                    checkpoint();
                    Assert::fail('Cancelled task continued past the checkpoint.');
                }
            });
            $scope->task($worker->cancel(...));

            Expect::exception(TaskCancelled::class);
            $worker->await();
        });
    }

    public function immediateWakeReturnsWithoutDrivingTheLoop(): void
    {
        $ran = false;
        LOOP->queue(static function () use (&$ran) {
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
