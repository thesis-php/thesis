<?php

declare(strict_types=1);

namespace Thesis\Async\Event;

use Time\Duration;

/**
 * @api
 */
final readonly class TaskCancellationRequested implements TaskEvent
{
    /**
     * @param positive-int $taskId
     * @param ?positive-int $by
     */
    public function __construct(
        public int $taskId,
        public Duration $at,
        public CancelCause $cause,
        public ?int $by,
    ) {}
}
