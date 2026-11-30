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

    public static function real(): self
    {
        return new self(null);
    }

    public static function virtual(): self
    {
        return new self(ZERO);
    }

    public bool $isVirtual {
        get => $this->virtualNow !== null;
    }

    /**
     * @var \SplPriorityQueue<Duration, Timer>
     */
    private \SplPriorityQueue $queue;

    private int $activeCount = 0;

    private function __construct(
        private ?Duration $virtualNow,
    ) {
        $this->queue = new \SplPriorityQueue();
    }

    public function now(): Duration
    {
        return $this->virtualNow ?? Duration::fromSeconds(...hrtime());
    }

    public function advance(Duration $duration): void
    {
        $this->virtualNow = $this->virtualNow?->add($duration);
    }

    /**
     * @param (\Closure(): void)|Suspension $onExpiry
     * @return \Closure(): void disarms the timer, including after it has already fired or been disarmed
     */
    public function arm(Duration $duration, \Closure|Suspension $onExpiry): \Closure
    {
        $expiration = $this->now()->add(max($duration, ZERO));

        $timer = new Timer($expiration, $onExpiry);

        $this->queue->insert($timer, $expiration->negate());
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

    public function tillNext(): ?Duration
    {
        while (!$this->queue->isEmpty()) {
            /** @var Timer */
            $timer = $this->queue->top();

            if ($timer->onExpiry === null) {
                $this->queue->extract();

                continue;
            }

            return max(ZERO, $timer->expiration->sub($this->now()));
        }

        return null;
    }

    public function fireExpired(): void
    {
        $now = $this->now();

        try {
            while (!$this->queue->isEmpty()) {
                /** @var Timer */
                $timer = $this->queue->top();

                if ($timer->onExpiry === null) {
                    $this->queue->extract();

                    continue;
                }

                if ($timer->expiration > $now) {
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

                // Its destructor can disarm the next timer before it fires.
                unset($onExpiry);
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
            if ($timer->onExpiry !== null) {
                $this->queue->insert($timer, $timer->expiration->negate());
            }
        }
    }

    private function __clone() {}
}
