<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Thesis\AsyncX\Cancelled;
use Time\Duration;

/**
 * Stores expiring values under arbitrary string keys. Each backend reports its own storage errors.
 * Remote operations may propagate {@see Cancelled}. A cancelled write may already have reached the store.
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
