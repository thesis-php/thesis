<?php

declare(strict_types=1);

namespace Thesis\Async\Event;

use Thesis\SourceLocation\CallSite;
use Time\Duration;

/**
 * @api
 */
final readonly class TaskSuspended implements TaskEvent
{
    /**
     * @param positive-int $taskId
     * @param ?positive-int $target
     */
    public function __construct(
        public int $taskId,
        public Duration $at,
        public ?CallSite $callSite,
        public ?int $target,
    ) {}
}
