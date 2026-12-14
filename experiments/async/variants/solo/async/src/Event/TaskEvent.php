<?php

declare(strict_types=1);

namespace Thesis\Async\Event;

use Time\Duration;

/**
 * The runtime emits these task events. Application code must not implement or extend this interface.
 *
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
