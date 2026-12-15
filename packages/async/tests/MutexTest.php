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
        $enter = static fn(Semaphore $semaphore) => synchronized($semaphore, static fn() => 'nested');

        Assert::same(synchronized($mutex, static fn() => $enter($mutex)), 'nested');
    }

    public function keyedMutexCanReenterThroughAKeyedSemaphoreParameter(): void
    {
        $mutex = new KeyedMutex();
        $enter = static fn(KeyedSemaphore $semaphore) => synchronizedKey($semaphore, 'a', static fn() => 'nested');

        Assert::same(synchronizedKey($mutex, 'a', static fn() => $enter($mutex)), 'nested');
    }

    public function keyedMutexReportsOnlyTheHeldKey(): void
    {
        $mutex = new KeyedMutex();

        Assert::false($mutex->isLocked(1));
        synchronizedKey($mutex, 1, static function () use ($mutex) {
            Assert::true($mutex->isLocked('1'));
            Assert::false($mutex->isLocked('01'));
        });
        Assert::false($mutex->isLocked('1'));
    }

    public function nestedCallsReuseTheLastAvailablePermit(): void
    {
        $semaphore = new Semaphore(2);
        $other = $semaphore->acquire();
        $nested = static fn() => synchronized($semaphore, static fn() => 'nested');

        Assert::same(synchronized($semaphore, $nested), 'nested');
        Assert::true($semaphore->acquire()->release());
        $other->release();
    }

    public function keyedSemaphoreReleasesThePermitWhenTheCallbackFails(): void
    {
        $semaphore = new KeyedSemaphore(1);
        $error = new \RuntimeException();
        $fail = static fn() => throw $error;
        $nested = static fn() => synchronizedKey($semaphore, '1', $fail);

        Assert::same(thrown(static fn() => synchronizedKey($semaphore, 1, $nested)), $error);
        Assert::true($semaphore->acquire(1)->release());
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

        async(static function (Group $group) use ($semaphore) {
            $waiter = $group->task(static fn() => $semaphore->acquire('shared'));
            checkpoint();
            Assert::false($waiter->isDone);
            $waiter->cancel();
            Assert::instanceOf(thrown($waiter->await(...)), TaskCancelled::class);
        });

        $pools = new \ReflectionProperty(KeyedSemaphore::class, 'pools');
        $one->release();
        Assert::false($two->isReleased);
        $keys = $pools->getValue($semaphore);
        \assert(\is_array($keys));
        Assert::same(array_keys($keys), ['shared']);
        $two->release();
        Assert::same($pools->getValue($semaphore), []);
    }

    public function releasedLockDropsItsPermitPool(): void
    {
        $mutex = new Mutex();
        $lock = $mutex->acquire();
        $pool = new \ReflectionProperty(Semaphore::class, 'pool')->getValue($mutex);
        \assert($pool instanceof Internal\PermitPool);
        $ref = \WeakReference::create($pool);
        unset($mutex, $pool);

        Assert::instanceOf($ref->get(), Internal\PermitPool::class);
        $lock->release();

        Assert::null($ref->get());
    }

    public function releasedLockDropsItsKeyedSemaphore(): void
    {
        $semaphore = new KeyedSemaphore(1);
        $lock = $semaphore->acquire('key');
        $ref = \WeakReference::create($semaphore);
        unset($semaphore);
        Assert::instanceOf($ref->get(), KeyedSemaphore::class);
        $lock->release();

        Assert::null($ref->get());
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
            Assert::true($waiter->await()->release());
        });

        $pools = new \ReflectionProperty(KeyedSemaphore::class, 'pools');
        Assert::same($pools->getValue($mutex), []);
    }

    public function criticalSectionsDoNotInterleave(): void
    {
        $mutex = new Mutex();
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
            $reenter = static fn() => synchronizedKey($mutex, '1', static fn() => true);
            $next = $group->task(static fn() => synchronizedKey($mutex, 1, $reenter));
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
            $waiter = $group->task(static fn() => $mutex->acquire('0'));
            checkpoint();
            $lock->release();
            Assert::true($mutex->isLocked('0'));
            $waiter->cancel();

            Assert::instanceOf(thrown($waiter->await(...)), TaskCancelled::class);
        });

        Assert::false($mutex->isLocked('0'));
        $pools = new \ReflectionProperty(KeyedSemaphore::class, 'pools');
        Assert::same($pools->getValue($mutex), []);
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
}
