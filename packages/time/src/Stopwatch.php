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
        return new self();
    }

    private Duration $start;

    private Duration $lastLap;

    private function __construct()
    {
        $this->restart();
    }

    /**
     * Time since start() or the latest restart(), including all laps.
     */
    public function elapsed(): Duration
    {
        return monotonicTime()->sub($this->start);
    }

    /**
     * Time since the previous lap(). The first lap starts at start() or restart().
     */
    public function lap(): Duration
    {
        $now = monotonicTime();
        $lap = $now->sub($this->lastLap);
        $this->lastLap = $now;

        return $lap;
    }

    /**
     * Starts the total time and the first lap again from the same moment.
     */
    public function restart(): void
    {
        $this->lastLap = $this->start = monotonicTime();
    }
}
