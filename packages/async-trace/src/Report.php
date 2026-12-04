<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Time\Duration;

/**
 * What a tool of the trace has found, dispatched by the tool to the dispatcher of the trace that holds it.
 * A report holds only what is formatted already: a listener may keep it as long as it likes.
 * A listener of the reports runs inside a listener of `observe()`: it must not throw or suspend the fiber.
 *
 * @api
 * @phpstan-sealed CancelOrigin|BlockingRun|LongWait
 */
interface Report extends \Stringable
{
    /**
     * The task ID from the trace events.
     */
    public int $scope { get; }

    public Duration $at { get; }
}
