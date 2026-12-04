<?php

declare(strict_types=1);

namespace Thesis\Async\Trace\Internal;

use Thesis\Async\Trace\BlockingDetector;
use Time\Duration;

/**
 * The code that runs now without giving up control, as {@see BlockingDetector} keeps it.
 *
 * @internal
 */
final readonly class Run
{
    /**
     * @param non-empty-string $what
     * @param non-empty-string $from
     */
    public function __construct(
        public int $scope,
        public string $what,
        public Duration $at,
        public string $from,
    ) {}
}
