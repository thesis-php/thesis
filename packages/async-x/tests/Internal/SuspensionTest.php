<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Testo\Assert;
use Testo\Core\Exception\SkipTest;
use Testo\Test;
use Thesis\AsyncX\Group;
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

    public function assertsThatOnlyTheCurrentTaskSuspendsItself(): void
    {
        if (\ini_get('zend.assertions') !== '1') {
            throw new SkipTest('Requires zend.assertions=1.');
        }

        task(static function () {
            $owner = Task::current() ?? throw new \LogicException();
            task(static function () use ($owner) {
                $other = new \Fiber(static function () use ($owner) {
                    $owner->suspend(new Suspension());
                });

                try {
                    $other->start();
                } catch (\AssertionError $error) {
                    Assert::same($error->getMessage(), 'Only the current task can suspend itself.');

                    return;
                }

                Assert::fail('A foreign fiber replaced the waiting parent\'s suspension.');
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
