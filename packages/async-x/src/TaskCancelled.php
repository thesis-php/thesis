<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

/**
 * @api
 */
final class TaskCancelled extends \RuntimeException
{
    public function __construct(Cancelled $cancellation)
    {
        parent::__construct(previous: $cancellation);
    }
}
