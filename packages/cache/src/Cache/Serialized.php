<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Thesis\Cache;
use Time\Duration;

/**
 * Stores values in a string cache using the supplied callbacks.
 * Callback failures propagate to the caller. A write that fails to encode a value leaves the store unchanged.
 *
 * @api
 * @template V = mixed
 * @implements Cache<V>
 */
final readonly class Serialized implements Cache
{
    /**
     * Uses PHP serialization with a trusted store. Object hooks and autoloaders must run synchronously.
     * Reads throw \UnexpectedValueException if unserialize() issues a warning.
     *
     * @param Cache<string> $cache
     * @return self<mixed>
     */
    public static function php(Cache $cache): self
    {
        return new self($cache, serialize(...), self::deserializePhp(...));
    }

    /**
     * @throws \UnexpectedValueException if unserialize() issues a warning
     * @throws \Throwable if an object hook throws
     */
    private static function deserializePhp(string $bytes): mixed
    {
        /** @var \Closure(int, string, string, int): never $handler */
        static $handler = static function (int $level, string $message, string $file, int $line) {
            $warning = new \ErrorException($message, severity: $level, filename: $file, line: $line);

            throw new \UnexpectedValueException('Cannot unserialize cache entry.', previous: $warning);
        };

        set_error_handler($handler, E_WARNING);

        try {
            return unserialize($bytes);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @var \Closure(V): string
     */
    private \Closure $serialize;

    /**
     * @var \Closure(string): V
     */
    private \Closure $deserialize;

    /**
     * @param Cache<string> $cache
     * @param callable(V): string $serialize
     * @param callable(string): V $deserialize
     */
    public function __construct(
        private Cache $cache,
        callable $serialize,
        callable $deserialize,
    ) {
        $this->serialize = $serialize(...);
        $this->deserialize = $deserialize(...);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $bytes = $this->cache->get($key);

        return $bytes === null ? $default : ($this->deserialize)($bytes);
    }

    public function getOrCompute(string $key, callable $compute, null|Duration|callable $ttl = null): mixed
    {
        $computed = null;
        $duration = null;
        $bytes = $this->cache->getOrCompute(
            key: $key,
            compute: function (string $key) use ($compute, $ttl, &$computed, &$duration) {
                $value = $compute($key);
                $computed = [$value];
                $duration = \is_callable($ttl) ? $ttl($value) : $ttl;

                // The store discards this placeholder when the TTL skips storage.
                return self::expiresImmediately($duration) ? '' : ($this->serialize)($value);
            },
            ttl: static function () use (&$duration) {
                return $duration;
            },
        );

        return $computed === null ? ($this->deserialize)($bytes) : $computed[0];
    }

    public function set(string $key, mixed $value, ?Duration $ttl = null): void
    {
        if (self::expiresImmediately($ttl)) {
            $this->cache->delete($key);

            return;
        }

        $this->cache->set($key, ($this->serialize)($value), $ttl);
    }

    public function delete(string $key): void
    {
        $this->cache->delete($key);
    }

    private static function expiresImmediately(?Duration $ttl): bool
    {
        static $zero = Duration::fromSeconds(0);

        return $ttl !== null && $ttl <= $zero;
    }
}
