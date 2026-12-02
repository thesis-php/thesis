<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Time\Duration;
use function Thesis\Time\monotonicTime;
use const Thesis\Time\ZERO;

/**
 * @internal
 */
enum SystemClock implements Clock
{
    case Instance;

    public function now(): Duration
    {
        return monotonicTime();
    }

    public function burnCpu(Duration $duration): void
    {
        $end = monotonicTime()->add($duration);

        while (monotonicTime() < $end) {
            // Keep the current task on the CPU until the duration has passed.
        }
    }

    public function pollTimeout(Duration $deadline): Duration
    {
        return max(ZERO, $deadline->sub(monotonicTime()));
    }

    public function onIdle(Duration $deadline): void
    {
        // System time advances during the poll.
    }
}
