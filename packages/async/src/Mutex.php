<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * A semaphore with one permit.
 *
 * @api
 */
final class Mutex extends Semaphore
{
    /**
     * True while the mutex is held or reserved for a waiter that has yet to resume.
     */
    public bool $isLocked {
        get => $this->pool->isLocked;
    }

    public function __construct()
    {
        parent::__construct(1);
    }
}
