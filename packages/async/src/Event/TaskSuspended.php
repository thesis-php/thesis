<?php

declare(strict_types=1);

namespace Thesis\Async\Event;

use Thesis\SourceLocation\Caller;
use Time\Duration;

/**
 * @api
 */
final readonly class TaskSuspended implements TaskEvent
{
    public function __construct(
        public int $id,
        public Duration $at,
        public ?Caller $caller,
        public ?int $target,
    ) {}
}
