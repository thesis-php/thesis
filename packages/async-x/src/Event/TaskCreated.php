<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Event;

use Thesis\SourceLocation\Location;
use Time\Duration;

/**
 * @api
 */
final readonly class TaskCreated implements TaskEvent
{
    public function __construct(
        public int $id,
        public Duration $at,
        public ?int $parent,
        public bool $daemon,
        public ?string $name,
        public ?Duration $limit,
        public ?Location $location,
    ) {}
}
