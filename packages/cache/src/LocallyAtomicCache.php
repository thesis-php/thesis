<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Thesis\Async\KeyedMutex;
use Thesis\Cache\Internal\Missing;
use Time\Duration;
use function Thesis\Async\synchronizedKey;

/**
 * Serializes writes and cache fills per key within this process. Reads that hit bypass the lock.
 * The lock is reentrant within the caller's fiber. Only waiting for the lock checks cancellation here.
 * Cancellation during that wait skips the write. The store can still commit a write it has received.
 *
 * @api
 * @template V
 * @implements LoadingCache<V>
 */
final readonly class LocallyAtomicCache implements LoadingCache
{
    /**
     * @param Cache<V> $cache
     */
    public function __construct(
        private Cache $cache,
        private KeyedMutex $mutex = new KeyedMutex(),
    ) {}

    public function getOrCompute(string $key, callable $compute, ?Duration $ttl = null): mixed
    {
        $value = $this->cache->get($key, Missing::Value);

        if ($value !== Missing::Value) {
            return $value;
        }

        return synchronizedKey($this->mutex, $key, function () use ($key, $compute, $ttl) {
            $value = $this->cache->get($key, Missing::Value);

            if ($value !== Missing::Value) {
                return $value;
            }

            $value = $compute($key);
            $this->cache->set($key, $value, $ttl);

            return $value;
        });
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->cache->get($key, $default);
    }

    public function set(string $key, mixed $value, ?Duration $ttl = null): void
    {
        synchronizedKey($this->mutex, $key, fn() => $this->cache->set($key, $value, $ttl));
    }

    public function delete(string $key): void
    {
        synchronizedKey($this->mutex, $key, fn() => $this->cache->delete($key));
    }
}
