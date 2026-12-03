<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Test;
use function Thesis\Async\Tests\thrown;

#[Test]
final class LocalMutexTest
{
    public function releaseCallsBackOnceEvenIfItThrows(): void
    {
        $error = new \RuntimeException();
        $lock = new Lock(static fn() => throw $error);
        Assert::false($lock->isReleased);
        Assert::same(thrown($lock->release(...)), $error);
        Assert::true($lock->isReleased);
        Assert::false($lock->release());
    }

    public function aCancelledWaiterLeavesItsKeyAfterTheLastPermitIsReleased(): void
    {
        $semaphore = new LocalKeyedSemaphore(2);
        $one = $semaphore->acquire('shared');
        $two = $semaphore->acquire('shared');

        async(static function (Group $group) use ($semaphore) {
            $waiter = $group->task(static fn() => $semaphore->acquire('shared'));
            checkpoint();
            Assert::false($waiter->isDone);
            $waiter->cancel();
            Assert::instanceOf(thrown($waiter->await(...)), TaskCancelled::class);
        });

        $semaphores = new \ReflectionProperty(LocalKeyedSemaphore::class, 'semaphores');
        $one->release();
        $keys = $semaphores->getValue($semaphore);
        \assert(\is_array($keys));
        Assert::same(array_keys($keys), ['shared']);
        $two->release();
        Assert::same($semaphores->getValue($semaphore), []);
    }

    public function releasedLockDropsItsCallback(): void
    {
        $semaphore = new LocalSemaphore(1);
        $lock = $semaphore->acquire();
        $ref = \WeakReference::create($semaphore);
        unset($semaphore);
        $lock->release();

        Assert::null($ref->get());
    }

    public function releaseSkipsAWokenWaiterAndHandsOverOnlyOnePermit(): void
    {
        $semaphore = new LocalSemaphore(1);
        async(static function (Group $group) use ($semaphore) {
            $lock = $semaphore->acquire();
            $cancelled = $group->task($semaphore->acquire(...));
            $first = $group->task($semaphore->acquire(...));
            $second = $group->task($semaphore->acquire(...));
            checkpoint();
            $cancelled->cancel();
            $lock->release();
            Assert::instanceOf(thrown($cancelled->await(...)), TaskCancelled::class);

            $next = $first->await();
            Assert::false($second->isDone);
            $next->release();
            Assert::true($second->await()->release());
        });
    }

    public function cancelledHolderCompletesReleaseAfterYielding(): void
    {
        $released = false;
        async(static function (Group $group) use (&$released) {
            $task = $group->task(static function () use (&$released) {
                $lock = new Lock(static function () use (&$released) {
                    checkpoint();
                    $released = true;
                });

                try {
                    checkpoint();
                } finally {
                    $lock->release();
                }
            });
            checkpoint();
            $task->cancel();
            Assert::instanceOf(thrown($task->await(...)), TaskCancelled::class);
        });

        Assert::true($released);
    }

    public function criticalSectionsDoNotInterleave(): void
    {
        $mutex = new LocalMutex();
        $log = [];

        async(static function (Group $group) use ($mutex, &$log) {
            foreach (['a', 'b'] as $name) {
                $group->task(static function () use ($mutex, $name, &$log) {
                    synchronized($mutex, static function () use ($name, &$log) {
                        $log[] = $name . ' in';
                        checkpoint();
                        $log[] = $name . ' out';
                    });
                });
            }
        });

        Assert::same($log, ['a in', 'a out', 'b in', 'b out']);
    }

    public function acquireWaitsUntilHolderReleases(): void
    {
        $mutex = new LocalMutex();

        $log = async(static function (Group $group) use ($mutex) {
            $log = [];
            $lock = $mutex->acquire();
            $group->task(static function () use ($lock, &$log) {
                checkpoint();
                $log[] = 'released';
                $lock->release();
            });

            $mutex->acquire();
            $log[] = 'acquired';

            return $log;
        });

        Assert::same($log, ['released', 'acquired']);
    }

    public function cancellationAfterHandoverPassesTheKeyToTheNextWaiter(): void
    {
        async(static function (Group $group) {
            $mutex = new LocalKeyedMutex();
            $lock = $mutex->acquire(1);
            $first = $group->task(static fn() => $mutex->acquire('1'));
            checkpoint();
            $reenter = static fn() => synchronizedKey($mutex, '1', static fn() => true);
            $next = $group->task(static fn() => synchronizedKey($mutex, 1, $reenter));
            checkpoint();

            $lock->release();
            $first->cancel();

            Assert::instanceOf(thrown($first->await(...)), TaskCancelled::class);
            Assert::true($next->await());
        });
    }
}
