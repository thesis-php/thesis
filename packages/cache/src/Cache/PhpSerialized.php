<?php

declare(strict_types=1);

namespace Thesis\Cache;

/**
 * Uses PHP serialization with a trusted string cache. Object hooks must run synchronously.
 *
 * @api
 * @template V = mixed
 * @extends Serialized<V>
 */
final readonly class PhpSerialized extends Serialized
{
    protected function serialize(mixed $value): string
    {
        return serialize($value);
    }

    /**
     * @throws \UnexpectedValueException if unserialize() issues a warning
     * @throws \Throwable if an object hook throws
     */
    protected function deserialize(string $bytes): mixed
    {
        /** @var \Closure(int, string, string, int): never $handler */
        static $handler = static function (int $level, string $message, string $file, int $line) {
            $warning = new \ErrorException($message, severity: $level, filename: $file, line: $line);

            throw new \UnexpectedValueException('Cannot unserialize cache entry.', previous: $warning);
        };

        set_error_handler($handler, E_WARNING);

        try {
            /** @var V */
            $value = unserialize($bytes);

            return $value;
        } finally {
            restore_error_handler();
        }
    }
}
