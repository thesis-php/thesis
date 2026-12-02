<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

/**
 * @api
 */
final class TaskCancelled extends \RuntimeException
{
    /**
     * @internal
     */
    public function __construct(Cancelled $cancellation)
    {
        parent::__construct(previous: $cancellation);
    }
}
