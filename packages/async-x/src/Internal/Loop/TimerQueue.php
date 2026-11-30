<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Thesis\AsyncX\Internal\Suspension;
use Time\Duration;

/**
 * @internal
 */
final class TimerQueue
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

    /**
     * @param (\Closure(): void)|Suspension $onExpiry
     * @return \Closure(): void cancels the timer if it is still pending
     */
    public function add(Duration $deadline, \Closure|Suspension $onExpiry): \Closure
    {
        $timer = new Timer($deadline, $onExpiry);

        $this->queue->insert($timer, $deadline->negate());
        ++$this->activeCount;

        return function () use ($timer) {
            if ($timer->onExpiry !== null) {
                --$this->activeCount;

                try {
                    $timer->onExpiry = null;
                } finally {
                    $this->compactIfNeeded();
                }
            }
        };
    }

    public function nextDeadline(): ?Duration
    {
        while (!$this->queue->isEmpty()) {
            /** @var Timer */
            $timer = $this->queue->top();

            if ($timer->onExpiry === null) {
                $this->queue->extract();

                continue;
            }

            return $timer->deadline;
        }

        return null;
    }

    public function runDue(Duration $now): void
    {
        try {
            while (!$this->queue->isEmpty()) {
                /** @var Timer */
                $timer = $this->queue->top();

                if ($timer->onExpiry === null) {
                    $this->queue->extract();

                    continue;
                }

                if ($timer->deadline > $now) {
                    return;
                }

                $onExpiry = $timer->onExpiry;

                $timer->onExpiry = null;
                $this->queue->extract();
                --$this->activeCount;

                if ($onExpiry instanceof Suspension) {
                    $onExpiry->wake();
                } else {
                    $onExpiry();
                }

                // Its destructor can cancel the next timer before it runs.
                unset($onExpiry);
            }
        } finally {
            $this->compactIfNeeded();
        }
    }

    public function clear(): void
    {
        while (!$this->queue->isEmpty()) {
            /** @var Timer */
            $timer = $this->queue->extract();

            if ($timer->onExpiry !== null) {
                --$this->activeCount;
                $timer->onExpiry = null;
            }
        }
    }

    private function compactIfNeeded(): void
    {
        // Compact when the heap exceeds the minimum size and cancelled timers outnumber active timers.
        if ($this->queue->count() <= max(self::MIN_COMPACTION_SIZE, 2 * $this->activeCount)) {
            return;
        }

        $old = $this->queue;
        $this->queue = new \SplPriorityQueue();

        foreach ($old as $timer) {
            if ($timer->onExpiry !== null) {
                $this->queue->insert($timer, $timer->deadline->negate());
            }
        }
    }

    private function __clone() {}
}
