<?php

declare(strict_types=1);

namespace Thesis\Async\Event;

use Time\Duration;

/**
 * @api
 */
final readonly class TaskResumed implements TaskEvent
{
    /**
     * @param positive-int $taskId
     */
    public function __construct(
        public int $taskId,
        public Duration $at,
    ) {}
}
