<?php

declare(strict_types=1);

namespace Thesis\Async\Event;

use Time\Duration;

/**
 * @api
 */
final readonly class TaskBodyEnded implements TaskEvent
{
    public function __construct(
        public int $id,
        public Duration $at,
        public ?\Throwable $error,
    ) {}
}
