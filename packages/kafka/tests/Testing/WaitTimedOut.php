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
final class WaitTimedOut extends Exception
{
    public function __construct(
        public readonly string $expected,
        public readonly string $seen,
        public readonly Duration $timeout,
        ?TimedOut $previous = null,
    ) {
        parent::__construct(
            \sprintf('Waited %s for %s. Last seen: %s.', formatDuration($timeout), $expected, $seen),
            previous: $previous,
        );
    }
}
