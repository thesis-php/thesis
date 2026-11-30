<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

/**
 * Each key has its own pool of permits.
 *
 * @api
 */
interface KeyedSemaphore
{
    /**
     * Follows {@see Semaphore::acquire()} for one PHP array key (e.g. 1 and '1' share a permit pool).
     */
    public function acquire(int|string $key): Lock;
}
