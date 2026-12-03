<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Event;

use Time\Duration;

/**
 * @api
 */
final readonly class TaskCancellationRequested implements TaskEvent
{
    public function __construct(
        public int $id,
        public Duration $at,
        public CancelCause $cause,
        public ?int $by,
    ) {}
}
