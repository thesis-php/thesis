<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Cancelled;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use function Thesis\Async\async;
use function Thesis\Async\checkpoint;
use function Thesis\Async\delay;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Async\virtualTime;
use function Thesis\Time\sec;

#[Test]
final class SuspensionTest
{
    public function nestedLoopKeepsTheOuterWorkersUntilTheirWaitsEnd(): void
    {
        async(static function (Group $group) {
            /** @var Deferred<null> */
            $ready = new Deferred();
            $child = $group->task($ready->await(...));
            checkpoint();

            $parked = Loop::$parked;
            \assert($parked !== null);
            Assert::count($parked, 1);
            LOOP->queue(static function () use ($parked, $ready) {
                async(static function () use ($parked) {
                    Assert::true(Loop::$parked === $parked);
                });
                Assert::true(Loop::$parked === $parked);
                $ready->complete(null);
            });
            $child->await();
            Assert::count($parked, 0);
        });
        Assert::true(Loop::$parked === null);
    }

    public function anEscapingLoopReturnsASleepingWorkerToItsSuspension(): void
    {
        /** @var Deferred<int> */
        $ready = new Deferred();
        $task = new Task($ready->await(...));
        $failure = new \DomainException();
        LOOP->queue(static fn() => throw $failure);
        Assert::same(\Thesis\Async\Tests\thrown($task->await(...)), $failure);
        Assert::true(Loop::$parked === null);
        gc_collect_cycles();

        $ready->complete(42);
        Assert::same($task->await(), 42);
    }

    public function aTimerKeepsATaskStartedFromAnUnreferencedFiberAlive(): void
    {
        virtualTime(static function () {
            $finished = false;
            new \Fiber(static function () use (&$finished) {
                async(static fn() => delay(sec(2)));
                $finished = true;
            })->start();

            delay(sec(1));
            gc_collect_cycles();
            delay(sec(2));
            Assert::true($finished);
        });
    }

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
            /** @var \SplObjectStorage<Suspension, null> */
            $readers = new \SplObjectStorage();
            /** @var \SplQueue<string> */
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

    public function childBorrowsTheParentWaitUntilTheLoopResumesTheParent(): void
    {
        async(static function (Group $parent) {
            $child = $parent->task(static function (Group $child) {
                gc_collect_cycles();
                $wait = self::parentWait($child);
                Assert::instanceOf($wait, \WeakReference::class);
                Assert::true($wait->get() instanceof Suspension);

                return $wait;
            });

            $wait = $child->await();
            // The loop holds the current suspension until resumeFiber() returns.
            checkpoint();
            Assert::null($wait->get());
        });
    }

    public function shieldedParentSurvivesCollectionUntilItsChildWakesIt(): void
    {
        async(static function (Group $parent) {
            $child = $parent->task(self::collectDuringStrongWait(...));
            $wait = shield($child->await(...));
            checkpoint();
            Assert::null($wait->get());
        });
    }

    public function deadlineBodyKeepsTheCallerAliveUntilTheJoinEnds(): void
    {
        async(static function () {
            $wait = timeout(sec(60), self::collectDuringStrongWait(...));
            checkpoint();
            Assert::null($wait->get());
        });
    }

    public function cancelledParentReleasesItsWaitBeforeTheChildFinishes(): void
    {
        async(static function (Group $root) {
            /** @var Deferred<null> */
            $release = new Deferred();
            $parent = $root->task(static function (Group $parent) use ($root, $release) {
                $child = $parent->task(static function () use ($root, $release) {
                    $root->cancelChildren();
                    shield($release->await(...));
                });

                try {
                    $child->await();
                } finally {
                    $release->complete(null);
                    Assert::false($child->isDone);
                    Assert::same(new \ReflectionProperty(Task::class, 'joinSuspensions')->getValue($child), []);
                }
            });

            Expect::exception(TaskCancelled::class);
            $parent->await();
        });
    }

    public function siblingWaitSurvivesCollectionUntilTheTargetFinishes(): void
    {
        async(static function (Group $group) {
            /** @var Deferred<null> */
            $ready = new Deferred();
            $target = $group->task(static function (Group $target) use ($ready) {
                $ready->await();
                gc_collect_cycles();
                $waits = new \ReflectionProperty(Task::class, 'joinSuspensions')->getValue($target);
                \assert(\is_array($waits));
                Assert::true(array_first($waits) instanceof Suspension);

                return 42;
            });
            $waiter = $group->task(static function () use ($ready, $target) {
                $ready->complete(null);

                return $target->await();
            });

            Assert::same($waiter->await(), 42);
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
                $reference = \WeakReference::create($fiber);
                unset($fiber);
                gc_collect_cycles();

                Assert::true($reference->get() instanceof \Fiber);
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
        /** @var \SplQueue<Suspension> */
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

    private static function parentWait(Group $child): mixed
    {
        $waits = new \ReflectionProperty(Task::class, 'joinSuspensions')->getValue($child);
        \assert(\is_array($waits));

        return $waits['parent'] ?? null;
    }

    /**
     * @return \WeakReference<Suspension>
     */
    private static function collectDuringStrongWait(Group $child): \WeakReference
    {
        gc_collect_cycles();
        $wait = self::parentWait($child);
        Assert::instanceOf($wait, Suspension::class);

        return \WeakReference::create($wait);
    }
}
