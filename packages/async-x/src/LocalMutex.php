<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

/**
 * An in-process mutex with FIFO acquisition.
 *
 * @api
 */
final readonly class LocalMutex implements Mutex
{
    private LocalSemaphore $semaphore;

    public function __construct()
    {
        $this->semaphore = new LocalSemaphore(1);
    }

    public function acquire(): Lock
    {
        return $this->semaphore->acquire();
    }

    private function __clone() {}
}
