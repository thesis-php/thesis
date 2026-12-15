<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * A keyed semaphore with one permit per key.
 *
 * @api
 */
final class KeyedMutex extends KeyedSemaphore
{
    public function __construct()
    {
        parent::__construct(1);
    }

    /**
     * True while the key is held or reserved for a waiter that has yet to resume.
     */
    public function isLocked(int|string $key): bool
    {
        return $this->pools[$key]->isLocked ?? false;
    }
}
