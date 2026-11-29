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
     * @param callable(): void $onExpiry
     * @param Suspension|(callable(): void) $body
     */
    public function withTimer(Duration $duration, callable $onExpiry, callable|Suspension $body): void
    {
        $expiration = self::now()->add(max($duration, ZERO));
        $timer = new Timer($expiration, $onExpiry);
        // Firing the timer can release the callback while the body is still waiting.
        unset($onExpiry);
        $this->heap->insert($timer, $expiration->negate());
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
        $timer = $this->next();

        return $timer === null ? null : max(ZERO, $timer->expiration->sub(self::now()));
    }

    public function fireExpired(Duration $now): void
    {
        while (null !== $timer = $this->next()) {
            // A callback can add a timer at the same clock reading as this turn.
            if ($timer->expiration >= $now) {
                return;
            }

            $this->heap->extract();
            $this->remove($timer)();
        }
    }

    /**
     * @return \Closure(): void the active timer's callback
     */
    private function remove(Timer $timer): \Closure
    {
        $callback = $timer->callback;
        \assert($callback !== null);

        $timer->callback = null;
        --$this->pending;

        if ($this->heap->count() > max(self::MIN_COMPACTION_SIZE, 2 * $this->pending)) {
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

    private function next(): ?Timer
    {
        while (!$this->heap->isEmpty()) {
            /** @var Timer $timer */
            $timer = $this->heap->top();

            if ($timer->callback !== null) {
                return $timer;
            }

            $this->heap->extract();
        }

        return null;
    }
}
