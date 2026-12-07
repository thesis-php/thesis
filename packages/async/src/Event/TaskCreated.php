<?php

declare(strict_types=1);

namespace Thesis\Async\Event;

use Thesis\SourceLocation\Location;
use Time\Duration;

/**
 * @api
 */
final readonly class TaskCreated implements TaskEvent
{
    /**
     * @param positive-int $taskId
     * @param ?positive-int $parent
     */
    public function __construct(
        public int $taskId,
        public Duration $at,
        public ?int $parent,
        public bool $daemon,
        public ?string $name,
        public ?Duration $limit,
        public ?Location $location,
    ) {}
}
