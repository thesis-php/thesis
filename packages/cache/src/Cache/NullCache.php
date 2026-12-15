<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Thesis\Cache;
use Time\Duration;

/**
 * Discards writes and returns the supplied default on every read.
 * Each getOrCompute() runs the computation and any TTL callback independently.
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

    public function take(string $key, mixed $default = null): mixed
    {
        return $default;
    }

    public function getOrCompute(string $key, callable $compute, null|Duration|callable $ttl = null): mixed
    {
        $value = $compute($key);

        if (\is_callable($ttl)) {
            $ttl($value);
        }

        return $value;
    }

    public function set(string $key, mixed $value, ?Duration $ttl = null): void {}

    public function delete(string $key): void {}
}
