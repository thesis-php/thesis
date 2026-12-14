<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * Thrown when the current task observes cancellation.
 *
 * @api
 */
final class Cancelled extends \Error
{
    /**
     * @internal
     */
    public function __construct()
    {
        parent::__construct('The task is cancelled.');
    }
}
