<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * A semaphore with one permit.
 *
 * @api
 */
final readonly class Mutex extends Semaphore
{
    public function __construct()
    {
        parent::__construct(1);
    }
}
