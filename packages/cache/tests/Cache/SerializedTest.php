<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Testo\Assert;
use Testo\Test;

#[Test]
final class SerializedTest
{
    public function usesTheSubclassFormatForEveryReadAndWrite(): void
    {
        $store = new RecordingCache();
        $cache = new /**
         * @extends Serialized<bool>
         */ readonly class ($store) extends Serialized {
            protected function serialize(mixed $value): string
            {
                return $value ? 'yes' : 'no';
            }

            protected function deserialize(string $bytes): bool
            {
                return $bytes === 'yes';
            }
        };

        $cache->set('a', false);
        Assert::same($store->calls, [['set', 'a', 'no', null]]);
        Assert::true($cache->getOrCompute('b', static fn() => true));
        Assert::same($store->encoded, 'yes');

        $store->hit = 'yes';
        Assert::true($cache->get('a'));
        Assert::true($cache->take('a'));
        Assert::true($cache->getOrCompute('b', static fn() => false));
    }
}
