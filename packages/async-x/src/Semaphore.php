<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

/**
 * Limits concurrent holders to a fixed number of permits.
 *
 * @api
 */
interface Semaphore
{
    /**
     * Each call takes a separate permit. Cancellation interrupts a pending wait.
     * If acquisition fails after taking a permit, release it before throwing.
     */
    public function acquire(): Lock;
}
