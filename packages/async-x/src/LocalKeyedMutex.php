<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

/**
 * An in-process mutex with FIFO acquisition per key.
 *
 * @api
 */
final readonly class LocalKeyedMutex implements KeyedMutex
{
    private LocalKeyedSemaphore $semaphore;

    public function __construct()
    {
        $this->semaphore = new LocalKeyedSemaphore(1);
    }

    public function acquire(int|string $key): Lock
    {
        return $this->semaphore->acquire($key);
    }

    private function __clone() {}
}
