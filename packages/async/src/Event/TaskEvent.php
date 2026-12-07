<?php

declare(strict_types=1);

namespace Thesis\Async\Event;

use Time\Duration;

/**
 * @api
 * @phpstan-sealed TaskCreated|TaskStarted|TaskSuspended|TaskResumed|TaskCancellationRequested|TaskBodyEnded|TaskEnded
 */
interface TaskEvent
{
    /**
     * @var positive-int
     */
    public int $taskId { get; }

    public Duration $at { get; }
}
