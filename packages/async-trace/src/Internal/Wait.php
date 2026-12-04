<?php

declare(strict_types=1);

namespace Thesis\Async\Trace\Internal;

use Thesis\Async\Trace\LongWaitDetector;
use Time\Duration;

/**
 * A wait not reported yet, as {@see LongWaitDetector} keeps it.
 *
 * @internal
 */
final readonly class Wait
{
    /**
     * @param non-empty-string $what
     * @param non-empty-string $wait
     */
    public function __construct(
        public int $scope,
        public string $what,
        public Duration $at,
        public string $wait,
    ) {}
}
