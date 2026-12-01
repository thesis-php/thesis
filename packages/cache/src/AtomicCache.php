<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Thesis\AsyncX\KeyedMutex;
use Thesis\AsyncX\LocalKeyedMutex;
use Thesis\Cache\Internal\Missing;
use Time\Duration;
use function Thesis\AsyncX\synchronizedKey;

/**
 * Serializes writes and cache fills per key. Reads that hit bypass the lock.
 * The lock is reentrant within the caller's fiber. A write cancelled while waiting has no effect.
 *
 * @api
 * @template V
 * @implements Cache<V>
 */
final readonly class AtomicCache implements Cache
{
    /**
     * @param Cache<V> $cache
     */
    public function __construct(
        private Cache $cache,
        private KeyedMutex $mutex = new LocalKeyedMutex(),
    ) {}

    /**
     * Returns the cached value, including null. On a miss, calls $compute under the key's lock and stores its result
     * with $ttl. Errors propagate to the caller. If the key stays missing, the next waiter retries.
     *
     * @param callable(string): V $compute gets the key
     * @return V
     */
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
