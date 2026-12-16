<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Test;
use function Thesis\Async\Tests\thrown;

#[Test]
final class MutexTest
{
    public function mutexCanReenterThroughASemaphoreParameter(): void
    {
        $mutex = new Mutex();
        $enter = static fn(Semaphore $semaphore) => $semaphore->synchronized(static fn() => 'nested');

        Assert::same($mutex->synchronized(static fn() => $enter($mutex)), 'nested');
    }

    public function keyedMutexCanReenterThroughAKeyedSemaphoreParameter(): void
    {
        $mutex = new KeyedMutex();
        $enter = static fn(KeyedSemaphore $semaphore) => $semaphore->synchronized('a', static fn() => 'nested');

        Assert::same($mutex->synchronized('a', static fn() => $enter($mutex)), 'nested');
    }

    public function keyedMutexReportsOnlyTheHeldKey(): void
    {
        $mutex = new KeyedMutex();

        Assert::false($mutex->isLocked(1));
        $mutex->synchronized(1, static function () use ($mutex) {
            Assert::true($mutex->isLocked('1'));
            Assert::false($mutex->isLocked('01'));
        });
        Assert::false($mutex->isLocked('1'));
    }

    public function nestedCallsReuseTheLastAvailablePermit(): void
    {
        $semaphore = new Semaphore(2);
        $other = $semaphore->acquire();
        $nested = static fn() => $semaphore->synchronized(static fn() => 'nested');

        Assert::same($semaphore->synchronized($nested), 'nested');
        Assert::true($semaphore->acquire()->release());
        $other->release();
    }

    public function keyedSemaphoreReleasesThePermitWhenTheCallbackFails(): void
    {
        $semaphore = new KeyedSemaphore(1);
        $error = new \RuntimeException();
        $fail = static fn() => throw $error;
        $nested = static fn() => $semaphore->synchronized('1', $fail);

        Assert::same(thrown(static fn() => $semaphore->synchronized(1, $nested)), $error);
        Assert::true($semaphore->acquire(1)->release());
    }

    public function nestedKeysRestoreTheOuterKeyAfterFailure(): void
    {
        $mutex = new KeyedMutex();
        $mutex->synchronized('outer', static function () use ($mutex) {
            $error = new \DomainException();
            $fail = static fn() => throw $error;
            Assert::same(thrown(static fn() => $mutex->synchronized('inner', $fail)), $error);
            Assert::false($mutex->isLocked('inner'));
            $mutex->synchronized('inner', static function () use ($mutex) {
                Assert::true($mutex->isLocked('inner'));
                $mutex->synchronized('outer', static fn() => Assert::true($mutex->isLocked('outer')));
            });
        });
        Assert::false($mutex->isLocked('outer'));
    }

    public function aSuspendedCallbackDoesNotKeepItsFiberAlive(): void
    {
        $mutex = new Mutex();
        $fiber = new \Fiber(static fn() => $mutex->synchronized(static fn() => \Fiber::suspend()));
        $fiber->start();
        Assert::true($mutex->isLocked);
        $ref = \WeakReference::create($fiber);
        unset($fiber);

        Assert::null($ref->get());
        Assert::false($mutex->isLocked);
    }

    public function aFailedCallbackDoesNotLetTheNextCallBypassALock(): void
    {
        $mutex = new Mutex();
        $error = new \DomainException();
        Assert::same(thrown(static fn() => $mutex->synchronized(static fn() => throw $error)), $error);

        $lock = $mutex->acquire();
        Assert::instanceOf(thrown(static fn() => $mutex->synchronized(static fn() => null)), Deadlock::class);
        $lock->release();
    }

    public function theFirstHolderCanReenterAfterAnotherFiberTakesTheLastPermit(): void
    {
        $semaphore = new Semaphore(2);
        async(static function (Group $group) use ($semaphore) {
            $enter = static function () use ($semaphore) {
                checkpoint();

                return $semaphore->synchronized(static fn() => 'nested');
            };
            $first = $group->task(static fn() => $semaphore->synchronized($enter));
            checkpoint();

            Assert::same($semaphore->synchronized($first->await(...)), 'nested');
        });
    }

    public function lockReturnsItsPermitOnlyOnce(): void
    {
        $mutex = new Mutex();
        Assert::false($mutex->isLocked);
        $lock = $mutex->acquire();

        Assert::true($mutex->isLocked);
        Assert::false($lock->isReleased);
        Assert::true($lock->release());
        Assert::false($mutex->isLocked);

        $next = $mutex->acquire();
        Assert::true($lock->isReleased);
        Assert::false($lock->release());
        Assert::false($next->isReleased);
        Assert::instanceOf(thrown($mutex->acquire(...)), Deadlock::class);
        $next->release();
    }

    public function aCancelledWaiterLeavesItsKeyAfterTheLastPermitIsReleased(): void
    {
        $semaphore = new KeyedSemaphore(2);
        $one = $semaphore->acquire('shared');
        $two = $semaphore->acquire('shared');
        $pool = self::poolOf($one);

        async(static function (Group $group) use ($semaphore) {
            $waiter = $group->task(static fn() => $semaphore->acquire('shared'));
            checkpoint();
            Assert::false($waiter->isDone);
            $waiter->cancel();
            Assert::instanceOf(thrown($waiter->await(...)), TaskCancelled::class);
        });

        $one->release();
        Assert::false($two->isReleased);
        $next = $semaphore->acquire('shared');
        Assert::same(self::poolOf($next)->get(), $pool->get());
        $next->release();
        $two->release();
        Assert::null($pool->get());
    }

    public function releasedLockDropsItsPermitPool(): void
    {
        $mutex = new Mutex();
        $lock = $mutex->acquire();
        $ref = self::poolOf($lock);
        unset($mutex);

        Assert::instanceOf($ref->get(), Internal\PermitPool::class);
        $lock->release();

        Assert::null($ref->get());
    }

    public function aLockKeepsItsPoolButNotTheKeyedSemaphoreAlive(): void
    {
        $semaphore = new KeyedSemaphore(1);
        $lock = $semaphore->acquire('key');
        $ref = \WeakReference::create($semaphore);
        $pool = self::poolOf($lock);
        unset($semaphore);
        Assert::null($ref->get());
        Assert::instanceOf($pool->get(), Internal\PermitPool::class);
        $lock->release();

        Assert::null($pool->get());
    }

    public function releaseSkipsAWokenWaiterAndHandsOverOnlyOnePermit(): void
    {
        $mutex = new Mutex();
        async(static function (Group $group) use ($mutex) {
            $lock = $mutex->acquire();
            $cancelled = $group->task($mutex->acquire(...));
            $first = $group->task($mutex->acquire(...));
            $second = $group->task($mutex->acquire(...));
            checkpoint();
            $cancelled->cancel();
            $lock->release();
            Assert::true($mutex->isLocked);
            Assert::instanceOf(thrown($cancelled->await(...)), TaskCancelled::class);

            $next = $first->await();
            Assert::false($second->isDone);
            $next->release();
            Assert::true($second->await()->release());
            Assert::false($mutex->isLocked);
        });
    }

    public function cancelledHolderHandsOverItsKeyWhenTheLockIsDropped(): void
    {
        $mutex = new KeyedMutex();

        async(static function (Group $group) use ($mutex) {
            $holder = $group->task(static function () use ($mutex) {
                $lock = $mutex->acquire('key');
                new Deferred()->await();
            });
            checkpoint();
            $waiter = $group->task(static fn() => $mutex->acquire('key'));
            checkpoint();
            Assert::false($waiter->isDone);
            $holder->cancel();

            Assert::instanceOf(thrown($holder->await(...)), TaskCancelled::class);
            $lock = $waiter->await();
            $pool = self::poolOf($lock);
            Assert::true($lock->release());
            Assert::null($pool->get());
        });
    }

    public function criticalSectionsDoNotInterleave(): void
    {
        $mutex = new Mutex();
        $log = [];

        async(static function (Group $group) use ($mutex, &$log) {
            foreach (['a', 'b'] as $name) {
                $group->task(static function () use ($mutex, $name, &$log) {
                    $mutex->synchronized(static function () use ($name, &$log) {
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
        $mutex = new Mutex();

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
            $mutex = new KeyedMutex();
            $lock = $mutex->acquire(1);
            $first = $group->task(static fn() => $mutex->acquire('1'));
            checkpoint();
            $reenter = static fn() => $mutex->synchronized('1', static fn() => true);
            $next = $group->task(static fn() => $mutex->synchronized(1, $reenter));
            checkpoint();

            $lock->release();
            $first->cancel();

            Assert::instanceOf(thrown($first->await(...)), TaskCancelled::class);
            Assert::true($next->await());
        });
    }

    public function cancellationOfTheLastWaiterAfterHandoverDropsTheKey(): void
    {
        $mutex = new KeyedMutex();

        async(static function (Group $group) use ($mutex) {
            $lock = $mutex->acquire(0);
            $pool = self::poolOf($lock);
            $waiter = $group->task(static fn() => $mutex->acquire('0'));
            checkpoint();
            $lock->release();
            Assert::true($mutex->isLocked('0'));
            $waiter->cancel();

            Assert::instanceOf(thrown($waiter->await(...)), TaskCancelled::class);
            Assert::null($pool->get());
        });

        Assert::false($mutex->isLocked('0'));
    }

    public function aNewCallerCannotTakeAPermitReservedForAWaiter(): void
    {
        async(static function (Group $group) {
            $mutex = new KeyedMutex();
            $lock = $mutex->acquire('a');
            $waiter = $group->task(static fn() => $mutex->acquire('a'));
            checkpoint();
            $lock->release();
            $next = $group->task(static fn() => $mutex->acquire('a'));
            checkpoint();

            $handedOver = $waiter->await();
            Assert::false($next->isDone);
            $handedOver->release();
            Assert::true($next->await()->release());
        });
    }

    /**
     * @return \WeakReference<Internal\PermitPool>
     */
    private static function poolOf(Lock $lock): \WeakReference
    {
        $pool = new \ReflectionProperty(Lock::class, 'pool')->getValue($lock);
        \assert($pool instanceof Internal\PermitPool);

        return \WeakReference::create($pool);
    }
}
