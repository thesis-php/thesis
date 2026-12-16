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

    public ?string $hit = null;

    public ?string $encoded = null;

    public ?Duration $duration = null;

    public function get(string $key, mixed $default = null): mixed
    {
        $this->calls[] = ['get', $key, $default];

        return $this->hit ?? $default;
    }

    public function take(string $key, mixed $default = null): mixed
    {
        $this->calls[] = ['take', $key, $default];

        return $this->hit ?? $default;
    }

    public function getOrCompute(string $key, callable $compute, null|Duration|callable $ttl = null): mixed
    {
        $this->calls[] = ['getOrCompute', $key, $ttl];

        if ($this->hit !== null) {
            return $this->hit;
        }

        $value = $compute($key);
        $this->duration = \is_callable($ttl) ? $ttl($value) : $ttl;

        return $this->encoded = $value;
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
