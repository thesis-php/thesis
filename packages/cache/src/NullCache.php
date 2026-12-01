<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Time\Duration;

/**
 * Discards writes and returns the supplied default on every read.
 *
 * @api
 * @template V
 * @implements Cache<V>
 */
final readonly class NullCache implements Cache
{
    public function get(string $key, mixed $default = null): mixed
    {
        return $default;
    }

    public function set(string $key, mixed $value, ?Duration $ttl = null): void {}

    public function delete(string $key): void {}
}
