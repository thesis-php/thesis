<?php

declare(strict_types=1);

namespace Thesis\Time;

use Time\Duration;

/**
 * Measures real elapsed time on the system's monotonic clock.
 *
 * @api
 */
final class Stopwatch
{
    public static function start(): self
    {
        return new self(monotonicTime());
    }

    private Duration $lastLap;

    private function __construct(
        private readonly Duration $start,
    ) {
        $this->lastLap = $start;
    }

    /**
     * Time since start(), including all laps.
     */
    public function elapsed(): Duration
    {
        return monotonicTime()->sub($this->start);
    }

    /**
     * Time since the previous lap(), or since start() for the first lap.
     */
    public function lap(): Duration
    {
        $now = monotonicTime();
        $lap = $now->sub($this->lastLap);
        $this->lastLap = $now;

        return $lap;
    }
}
