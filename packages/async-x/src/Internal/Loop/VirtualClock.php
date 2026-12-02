<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Time\Duration;
use const Thesis\Time\ZERO_DURATION;

/**
 * @internal
 */
final class VirtualClock implements Clock
{
    public function __construct(
        private Duration $now,
    ) {}

    public function now(): Duration
    {
        return $this->now;
    }

    public function burnCpu(Duration $duration): void
    {
        $this->now = $this->now->add($duration);
    }

    public function pollTimeout(Duration $deadline): Duration
    {
        return ZERO_DURATION;
    }

    public function onIdle(Duration $deadline): void
    {
        $this->now = max($this->now, $deadline);
    }
}
