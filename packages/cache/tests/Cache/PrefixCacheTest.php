<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Testo\Assert;
use Testo\Test;
use Time\Duration;

#[Test]
final class PrefixCacheTest
{
    public function prefixesEveryOperationAndPreservesArguments(): void
    {
        $store = new RecordingCache();
        $cache = new PrefixCache($store, prefix: 'users:');
        $ttl = Duration::fromMinutes(1);

        $cache->set('1', 'user', $ttl);
        $value = $cache->get('2', 'missing');
        $cache->delete('3');
        $taken = $cache->take('4', 'absent');

        Assert::same($cache->prefix, 'users:');
        Assert::same($value, 'missing');
        Assert::same($taken, 'absent');
        Assert::same($store->calls, [
            ['set', 'users:1', 'user', $ttl],
            ['get', 'users:2', 'missing'],
            ['delete', 'users:3'],
            ['take', 'users:4', 'absent'],
        ]);
    }

    public function onlyTheStoreSeesThePrefixDuringLoading(): void
    {
        $store = new RecordingCache();
        $cache = new PrefixCache($store, prefix: 'users:');
        $ttl = static fn(string $value) => Duration::fromSeconds(\strlen($value));

        $value = $cache->getOrCompute('42', static fn(string $key) => "user {$key}", $ttl);

        Assert::same($value, 'user 42');
        Assert::same($store->calls, [['getOrCompute', 'users:42', $ttl]]);
    }
}
