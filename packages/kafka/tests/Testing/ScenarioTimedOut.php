<?php

declare(strict_types=1);

namespace Thesis\Kafka\Testing;

use Thesis\Async\TimedOut;
use Thesis\Kafka\Exception;
use Time\Duration;
use function Thesis\Time\formatDuration;

/**
 * @internal
 */
final class ScenarioTimedOut extends Exception
{
    public function __construct(
        public readonly Duration $timeout,
        TimedOut $previous,
    ) {
        parent::__construct(
            \sprintf('The scenario did not finish within its time limit of %s.', formatDuration($timeout)),
            previous: $previous,
        );
    }
}
