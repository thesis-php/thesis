<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Thesis\Cache;
use Time\Duration;

/**
 * @implements Cache<string>
 */
final class RecordingCache implements Cache
{
    /**
     * @var list<array<mixed>>
     */
    public array $calls = [];

    public function get(string $key, mixed $default = null): mixed
    {
        $this->calls[] = ['get', $key, $default];

        return $default;
    }

    public function take(string $key, mixed $default = null): mixed
    {
        $this->calls[] = ['take', $key, $default];

        return $default;
    }

    public function getOrCompute(string $key, callable $compute, null|Duration|callable $ttl = null): mixed
    {
        $this->calls[] = ['getOrCompute', $key, $ttl];

        return $compute($key);
    }

    public function set(string $key, mixed $value, ?Duration $ttl = null): void
    {
        $this->calls[] = ['set', $key, $value, $ttl];
    }

    public function delete(string $key): void
    {
        $this->calls[] = ['delete', $key];
    }
}
