<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * @api
 */
final class TaskCancelled extends \RuntimeException
{
    public function __construct(?Cancelled $cancellation = null)
    {
        parent::__construct(previous: $cancellation);
    }
}
