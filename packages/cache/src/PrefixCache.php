<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Time\Duration;

/**
 * Prepends the prefix verbatim to each key. Choose disjoint prefixes when sharing a store.
 * An outer LocallyAtomicCache locks the unprefixed key.
 *
 * @api
 * @template V
 * @implements Cache<V>
 */
final readonly class PrefixCache implements Cache
{
    /**
     * @param Cache<V> $cache
     */
    public function __construct(
        private Cache $cache,
        public string $prefix,
    ) {}

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->cache->get($this->prefix . $key, $default);
    }

    public function set(string $key, mixed $value, ?Duration $ttl = null): void
    {
        $this->cache->set($this->prefix . $key, $value, $ttl);
    }

    public function delete(string $key): void
    {
        $this->cache->delete($this->prefix . $key);
    }
}
