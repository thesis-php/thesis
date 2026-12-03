<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Event;

use Time\Duration;

/**
 * @api
 * @phpstan-sealed TaskCreated|TaskStarted|TaskSuspended|TaskResumed|TaskCancellationRequested|TaskBodyEnded|TaskEnded
 */
interface TaskEvent
{
    public int $id { get; }

    public Duration $at { get; }
}
