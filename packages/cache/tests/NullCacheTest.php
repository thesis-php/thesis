<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Testo\Assert;
use Testo\Test;
use Thesis\TestoPlugin\RandomizeSchedule;
use Thesis\TestoPlugin\VirtualTime;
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

    public function deleteIsNotError(): void
    {
        $cache = new NullCache();

        $cache->delete('a');

        Assert::null($cache->get('a'));
    }
}
