<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * Prevents copying an object whose identity belongs to a single live operation.
 *
 * @api
 */
trait NonCopyable
{
    /**
     * @throws \BadMethodCallException
     */
    final public function __clone(): never
    {
        throw new \BadMethodCallException(\sprintf('"%s" is not cloneable', static::class));
    }

    /**
     * @throws \BadMethodCallException
     */
    final public function __serialize(): never
    {
        throw new \BadMethodCallException(\sprintf('"%s" is not serializable', static::class));
    }

    /**
     * @param array<mixed> $data
     * @throws \BadMethodCallException
     */
    final public function __unserialize(array $data): never
    {
        throw new \BadMethodCallException(\sprintf('"%s" is not serializable', static::class));
    }
}
