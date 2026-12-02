<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use function Thesis\AsyncX\Tests\thrown;

#[Test]
final class LocalMutexTest
{
    public function aWaiterFromAReleasedLoopDoesNotTakeThePermit(): void
    {
        $mutex = new LocalMutex();
        $lock = $mutex->acquire();
        $waiter = new \Fiber($mutex->acquire(...));
        virtualTime($waiter->start(...));

        $lock->release();
        $next = $mutex->acquire();
        $error = new \DomainException();
        Assert::same(thrown(static fn() => $waiter->throw($error)), $error);
        Assert::instanceOf(thrown($mutex->acquire(...)), Deadlock::class);
        Assert::true($next->release());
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
            $acquired = false;
            $next = $group->task(static function () use ($mutex, &$acquired) {
                synchronizedKey($mutex, 1, static function () use ($mutex, &$acquired) {
                    synchronizedKey($mutex, '1', static function () use (&$acquired) {
                        $acquired = true;
                    });
                });
            });
            checkpoint();

            $lock->release();
            $first->cancel();

            Assert::instanceOf(thrown($first->await(...)), TaskCancelled::class);
            $next->await();
            Assert::true($acquired);
        });
    }
}
