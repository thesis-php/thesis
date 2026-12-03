<?php

declare(strict_types=1);

namespace Thesis\Async\Event;

use Time\Duration;

/**
 * @api
 */
final readonly class TaskEnded implements TaskEvent
{
    public function __construct(
        public int $id,
        public Duration $at,
        public Outcome $outcome,
        public ?\Throwable $error,
    ) {}
}
