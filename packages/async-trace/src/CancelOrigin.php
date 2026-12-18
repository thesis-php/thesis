<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Thesis\Async\Event\CancelCause;
use Time\Duration;

/**
 * The request that caused a task to end cancelled:
 * `#3 task 'fetch' at /app/src/main.php:12 is cancelled by the deadline of task (timeout 2s) at /app/src/main.php:10`.
 *
 * @api
 */
final readonly class CancelOrigin implements \Stringable
{
    /**
     * @param non-empty-string $what the scope and where it is created: `task 'fetch' at /app/src/main.php:12`
     * @param Duration $at the moment of the cancellation, not of the end
     * @param ?int $by the task that issued the original cancellation request, or null
     * @param non-empty-string $reason the original request, including the source task when known
     */
    public function __construct(
        public int $scope,
        public string $what,
        public Duration $at,
        public CancelCause $cause,
        public ?int $by,
        public string $reason,
    ) {}

    public function __toString(): string
    {
        return "#{$this->scope} {$this->what} is cancelled by {$this->reason}";
    }
}
