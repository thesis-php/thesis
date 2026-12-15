<?php

declare(strict_types=1);

namespace Thesis;

use Time\Duration;

/**
 * Stores expiring values under arbitrary string keys. Each backend reports its own storage errors.
 * A cancelled write may already have reached a remote store.
 *
 * @api
 * @template V
 */
interface Cache
{
    /**
     * The value of $key, or $default if there is none or it has expired. A read does not prolong the TTL.
     *
     * @template D
     * @param D $default
     * @return V|D
     */
    public function get(string $key, mixed $default = null): mixed;

    /**
     * Atomically removes and returns the value of $key, including null.
     * Returns $default if the entry is missing or expired. Only one caller can take a given entry.
     *
     * @template D
     * @param D $default
     * @return V|D
     */
    public function take(string $key, mixed $default = null): mixed;

    /**
     * Returns a cached value, including null, without changing its expiry.
     * On a miss, calls $compute with the original key, stores the result with $ttl and returns it.
     * A TTL callback runs once per successful computation, before storage. A hit skips both callbacks.
     * If either callback throws, the cache does not store the result.
     * Each implementation defines which callers share a load and how writes interact with a pending load.
     * If the key stays missing, a waiting caller may run its own callback.
     *
     * @param callable(string): V $compute receives the key passed to getOrCompute()
     * @param Duration|(callable(V): ?Duration)|null $ttl a duration or a callback that receives the computed value.
     *     Null keeps the value until deletion or eviction. Zero or a negative duration skips storage.
     * @return V
     * @throws \Throwable if either callback or the store fails
     */
    public function getOrCompute(string $key, callable $compute, null|Duration|callable $ttl = null): mixed;

    /**
     * Replaces the value and TTL. Round positive TTLs up to the store's resolution and cap them at its maximum.
     *
     * @param V $value
     * @param ?Duration $ttl null keeps the entry until it is deleted or evicted; zero or negative deletes it
     */
    public function set(string $key, mixed $value, ?Duration $ttl = null): void;

    /**
     * Deletes $key. Deleting a missing key is not an error.
     */
    public function delete(string $key): void;
}
