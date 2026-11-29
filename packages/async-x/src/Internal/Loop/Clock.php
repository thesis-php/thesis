<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Thesis\AsyncX\Internal\Cancel;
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
     * @var \SplPriorityQueue<Duration, Delay>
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
     * @param callable(): void $callback
     */
    public function add(Duration $duration, callable $callback): Cancel
    {
        $expiration = self::now()->add(max($duration, ZERO));
        $delay = new Delay($this, $expiration, $callback);
        $this->heap->insert($delay, $expiration->negate());
        ++$this->pending;

        return $delay;
    }

    public function onTimerRemoved(): void
    {
        --$this->pending;

        if ($this->heap->count() <= max(self::MIN_COMPACTION_SIZE, 2 * $this->pending)) {
            return;
        }

        $old = $this->heap;
        $this->heap = new \SplPriorityQueue();

        foreach ($old as $timer) {
            if ($timer->callback !== null) {
                $this->heap->insert($timer, $timer->expiration->negate());
            }
        }
    }

    public function tillNext(): ?Duration
    {
        while (!$this->heap->isEmpty()) {
            /** @var Delay $watcher */
            $watcher = $this->heap->top();

            if ($watcher->callback !== null) {
                return max(ZERO, $watcher->expiration->sub(self::now()));
            }

            $this->heap->extract();
        }

        return null;
    }

    /**
     * @return ?callable(): void
     */
    public function expired(Duration $now): ?callable
    {
        while (!$this->heap->isEmpty()) {
            /** @var Delay $watcher */
            $watcher = $this->heap->top();

            // A callback can add a timer at the same clock reading as this turn.
            if ($watcher->expiration >= $now) {
                return null;
            }

            $this->heap->extract();

            $callback = $watcher->callback;

            if ($callback !== null) {
                $watcher->cancel();

                return $callback;
            }
        }

        return null;
    }
}
