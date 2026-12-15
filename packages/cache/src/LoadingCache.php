<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Time\Duration;

/**
 * A cache that coordinates concurrent loads of the same key. Each implementation defines which callers
 * share a load and how writes interact with a pending load.
 *
 * @api
 * @template V
 * @extends Cache<V>
 */
interface LoadingCache extends Cache
{
    /**
     * Returns a cached value, including null. On a miss, one caller computes the value and stores it with $ttl.
     * A hit keeps its original expiry. If the key stays missing, a waiting caller may run its own callback.
     *
     * @param callable(string): V $compute receives the missing key
     * @param ?Duration $ttl null keeps the value until deletion or eviction, zero or negative skips storage
     * @return V
     * @throws \Throwable if the caller's callback or the store fails
     */
    public function getOrCompute(string $key, callable $compute, ?Duration $ttl = null): mixed;
}
