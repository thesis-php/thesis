<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Thesis\AsyncX\Internal\Suspension;
use Time\Duration;
use const Thesis\Time\ZERO;

/**
 * @internal
 */
final class Clock
{
    private const int MIN_COMPACTION_SIZE = 64;

    /**
     * @var \SplPriorityQueue<Duration, Timer>
     */
    private \SplPriorityQueue $queue;

    private int $activeCount = 0;

    public function __construct()
    {
        $this->queue = new \SplPriorityQueue();
    }

    public static function now(): Duration
    {
        return Duration::fromSeconds(...hrtime());
    }

    /**
     * @param (\Closure(): void)|Suspension $onExpiry
     * @return \Closure(): void disarms the timer, including after it has already fired or been disarmed
     */
    public function arm(Duration $duration, \Closure|Suspension $onExpiry): \Closure
    {
        $expiration = self::now()->add(max($duration, ZERO));

        $timer = new Timer($expiration, $onExpiry);

        $this->queue->insert($timer, $expiration->negate());
        ++$this->activeCount;

        return function () use ($timer) {
            if ($timer->callback !== null) {
                --$this->activeCount;

                try {
                    $timer->callback = null;
                } finally {
                    $this->compactIfNeeded();
                }
            }
        };
    }

    public function tillNext(): ?Duration
    {
        while (!$this->queue->isEmpty()) {
            /** @var Timer */
            $timer = $this->queue->top();

            if ($timer->callback === null) {
                $this->queue->extract();

                continue;
            }

            return max(ZERO, $timer->expiration->sub(self::now()));
        }

        return null;
    }

    public function fireExpired(Duration $now): void
    {
        try {
            while (!$this->queue->isEmpty()) {
                /** @var Timer */
                $timer = $this->queue->top();

                if ($timer->callback === null) {
                    $this->queue->extract();

                    continue;
                }

                // A callback can add a timer at the same clock reading as this turn.
                if ($timer->expiration >= $now) {
                    return;
                }

                $callback = $timer->callback;

                $timer->callback = null;
                $this->queue->extract();
                --$this->activeCount;

                if ($callback instanceof Suspension) {
                    $callback->resume();
                } else {
                    $callback();
                }

                // Its destructor can disarm the next timer before it fires.
                unset($callback);
            }
        } finally {
            $this->compactIfNeeded();
        }
    }

    private function compactIfNeeded(): void
    {
        // Compact when the heap exceeds the minimum size and disarmed timers outnumber active timers.
        if ($this->queue->count() <= max(self::MIN_COMPACTION_SIZE, 2 * $this->activeCount)) {
            return;
        }

        $old = $this->queue;
        $this->queue = new \SplPriorityQueue();

        foreach ($old as $timer) {
            if ($timer->callback !== null) {
                $this->queue->insert($timer, $timer->expiration->negate());
            }
        }
    }

    private function __clone() {}
}
