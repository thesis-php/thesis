<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Thesis\Cache;
use Time\Duration;

/**
 * Prepends the prefix verbatim to each key. Choose disjoint prefixes when sharing a store.
 * The underlying cache coordinates loads and writes by the prefixed key.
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

    public function take(string $key, mixed $default = null): mixed
    {
        return $this->cache->take($this->prefix . $key, $default);
    }

    public function getOrCompute(string $key, callable $compute, null|Duration|callable $ttl = null): mixed
    {
        return $this->cache->getOrCompute($this->prefix . $key, static fn() => $compute($key), $ttl);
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
