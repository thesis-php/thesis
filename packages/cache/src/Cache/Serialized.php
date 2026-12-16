<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Thesis\Cache;
use Time\Duration;

/**
 * Stores values in a string cache using the format defined by the subclass.
 * If deserialization fails in take(), the store has already removed the entry.
 *
 * @api
 * @template V = mixed
 * @implements Cache<V>
 */
abstract readonly class Serialized implements Cache
{
    /**
     * @param Cache<string> $cache
     */
    public function __construct(
        private Cache $cache,
    ) {}

    final public function get(string $key, mixed $default = null): mixed
    {
        $bytes = $this->cache->get($key);

        return $bytes === null ? $default : $this->deserialize($bytes);
    }

    final public function take(string $key, mixed $default = null): mixed
    {
        $bytes = $this->cache->take($key);

        return $bytes === null ? $default : $this->deserialize($bytes);
    }

    final public function getOrCompute(string $key, callable $compute, null|Duration|callable $ttl = null): mixed
    {
        $computed = null;
        $duration = null;
        $bytes = $this->cache->getOrCompute(
            key: $key,
            compute: function (string $key) use ($compute, $ttl, &$computed, &$duration) {
                $value = $compute($key);
                $computed = [$value];
                $duration = \is_callable($ttl) ? $ttl($value) : $ttl;

                // The store discards this placeholder when the TTL skips storage.
                return self::expiresImmediately($duration) ? '' : $this->serialize($value);
            },
            ttl: static function () use (&$duration) {
                return $duration;
            },
        );

        return $computed === null ? $this->deserialize($bytes) : $computed[0];
    }

    final public function set(string $key, mixed $value, ?Duration $ttl = null): void
    {
        if (self::expiresImmediately($ttl)) {
            $this->cache->delete($key);

            return;
        }

        $this->cache->set($key, $this->serialize($value), $ttl);
    }

    final public function delete(string $key): void
    {
        $this->cache->delete($key);
    }

    /**
     * @param V $value
     */
    abstract protected function serialize(mixed $value): string;

    /**
     * @return V
     */
    abstract protected function deserialize(string $bytes): mixed;

    private static function expiresImmediately(?Duration $ttl): bool
    {
        static $zero = Duration::fromSeconds(0);

        return $ttl !== null && $ttl <= $zero;
    }
}
