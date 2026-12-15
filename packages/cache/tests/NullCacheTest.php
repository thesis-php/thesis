<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Testo\Assert;
use Testo\Test;
use Thesis\TestoPlugin\RandomizeSchedule;
use Thesis\TestoPlugin\VirtualTime;
use function Thesis\Cache\Tests\thrown;
use function Thesis\Time\hours;

#[Test]
#[VirtualTime, RandomizeSchedule]
final class NullCacheTest
{
    public function getReturnsDefaultAfterSet(): void
    {
        $cache = new NullCache();

        $cache->set('a', 'value');
        $cache->set('b', 'value', hours(1));

        Assert::null($cache->get('a'));
        Assert::same($cache->get('b', 'default'), 'default');
    }

    public function computesEveryTimeWithTheOriginalKey(): void
    {
        $cache = new NullCache();

        $first = $cache->getOrCompute('42', static fn(string $key) => "value of {$key}", hours(1));
        $second = $cache->getOrCompute('42', static fn() => 'another value');

        Assert::same($first, 'value of 42');
        Assert::same($second, 'another value');
        Assert::null($cache->get('42'));
    }

    public function propagatesTtlFailureEvenWhenCachingIsDisabled(): void
    {
        $cache = new NullCache();
        $failure = new \RuntimeException('Failed to determine TTL.');
        $ttl = static fn(mixed $value) => $value === 'value' ? throw $failure : null;

        $exception = thrown(static fn() => $cache->getOrCompute('a', static fn() => 'value', $ttl));

        Assert::true($exception === $failure);
    }

    public function deleteIsNotError(): void
    {
        $cache = new NullCache();

        $cache->delete('a');

        Assert::null($cache->get('a'));
    }
}
