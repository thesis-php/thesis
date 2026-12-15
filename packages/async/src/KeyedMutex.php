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
}
