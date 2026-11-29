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

    public private(set) int $pending = 0;

    private ?Timer $first = null;

    /**
     * @var \SplPriorityQueue<Duration, Timer>
     */
    private \SplPriorityQueue $heap;

    public function __construct()
    {
        $this->heap = new \SplPriorityQueue();
    }

    private function __clone() {}

    public static function now(): Duration
    {
        return Duration::fromSeconds(...hrtime());
    }

    /**
     * Keeps a one-shot timer armed while the body runs, including while it waits.
     *
     * @param Suspension|(callable(): void) $onExpiry
     * @param Suspension|(callable(): void) $body
     */
    public function withTimer(Duration $duration, callable|Suspension $onExpiry, callable|Suspension $body): void
    {
        $expiration = self::now()->add(max($duration, ZERO));
        $timer = new Timer($expiration, $onExpiry);
        // Firing the timer can release the callback while the body is still waiting.
        unset($onExpiry);

        if ($this->first === null) {
            $this->first = $timer;
        } elseif ($expiration < $this->first->expiration) {
            $this->heap->insert($this->first, $this->first->expiration->negate());
            $this->first = $timer;
        } else {
            $this->heap->insert($timer, $expiration->negate());
        }

        ++$this->pending;

        try {
            if ($body instanceof Suspension) {
                $body->suspend();
            } else {
                $body();
            }
        } finally {
            if ($timer->callback !== null) {
                $this->remove($timer);
            }
        }
    }

    public function tillNext(): ?Duration
    {
        $timer = $this->first;

        return $timer === null ? null : max(ZERO, $timer->expiration->sub(self::now()));
    }

    public function fireExpired(Duration $now): void
    {
        while (null !== $timer = $this->first) {
            // A callback can add a timer at the same clock reading as this turn.
            if ($timer->expiration >= $now) {
                return;
            }

            $callback = $this->remove($timer);
            if ($callback instanceof Suspension) {
                $callback->resume();
            } else {
                $callback();
            }

            // Releasing this callback can cancel the next timer.
            unset($callback);
        }
    }

    /**
     * @return (\Closure(): void)|Suspension the active timer's callback
     */
    private function remove(Timer $timer): \Closure|Suspension
    {
        $callback = $timer->callback;
        \assert($callback !== null);

        $timer->callback = null;
        --$this->pending;

        if ($timer === $this->first) {
            $this->first = $this->extractNext();
        }

        if ($this->pending > 0 && $this->heap->count() > max(self::MIN_COMPACTION_SIZE, 2 * $this->pending)) {
            $this->compact();
        }

        return $callback;
    }

    private function compact(): void
    {
        $old = $this->heap;
        $this->heap = new \SplPriorityQueue();

        foreach ($old as $timer) {
            if ($timer->callback !== null) {
                $this->heap->insert($timer, $timer->expiration->negate());
            }
        }
    }

    private function extractNext(): ?Timer
    {
        while (!$this->heap->isEmpty()) {
            /** @var Timer $timer */
            $timer = $this->heap->extract();

            if ($timer->callback !== null) {
                return $timer;
            }
        }

        return null;
    }
}
