<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\KeyedMutex;
use Thesis\TestoPlugin\RandomizeSchedule;
use Thesis\TestoPlugin\VirtualTime;
use function Thesis\Async\async;
use function Thesis\Async\delay;
use function Thesis\Async\timeout;
use function Thesis\Time\sec;

#[Test]
#[VirtualTime, RandomizeSchedule]
final class LocallyAtomicCacheTest extends LocalLoadingContract
{
    protected function createCache(): Cache
    {
        /** @var LocallyAtomicCache<string> */
        return new LocallyAtomicCache(new LocalCache());
    }

    protected function createLoadingCache(): LoadingCache
    {
        return new LocallyAtomicCache(new LocalCache());
    }

    public function prefixChangesTheStorageKeyAndPreservesTheCallbackKey(): void
    {
        $inner = new LocalCache();
        $cache = new LocallyAtomicCache(new PrefixCache($inner, 'users:'));

        $value = $cache->getOrCompute('a', static fn(string $key) => "value of {$key}", sec(10));

        Assert::same($value, 'value of a');
        Assert::same($inner->get('users:a'), 'value of a');
    }

    public function hitTakesNoLock(): void
    {
        $mutex = new KeyedMutex();
        $cache = new LocallyAtomicCache(new LocalCache(), $mutex);
        $cache->set('a', 'stored');
        $lock = $mutex->acquire('a');

        $value = timeout(sec(1), static fn() => $cache->getOrCompute('a', static fn() => 'computed'));
        $read = timeout(sec(1), static fn() => $cache->get('a'));

        Assert::same($value, 'stored');
        Assert::same($read, 'stored');
        $lock->release();
    }

    public function cachesSharingMutexComputeOnce(): void
    {
        $inner = new LocalCache();
        $mutex = new KeyedMutex();
        $first = new LocallyAtomicCache($inner, $mutex);
        $second = new LocallyAtomicCache($inner, $mutex);
        $computations = 0;
        $compute = static function () use (&$computations) {
            delay(sec(1));

            return ++$computations;
        };

        async(static function (Group $group) use ($first, $second, $compute) {
            $group->task(static fn() => $first->getOrCompute('a', $compute));
            $group->task(static fn() => $second->getOrCompute('a', $compute));
        });

        Assert::same($computations, 1);
    }
}
