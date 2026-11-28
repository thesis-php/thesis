<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Thesis\AsyncX\Internal\Cancel;
use Time\Duration;
use const Thesis\Time\ZERO;

/**
 * @internal
 */
final readonly class Clock
{
    /**
     * @var \SplPriorityQueue<Duration, Delay>
     */
    private \SplPriorityQueue $heap;

    public function __construct()
    {
        $this->heap = new \SplPriorityQueue();
    }

    public function now(): Duration
    {
        return Duration::fromSeconds(...hrtime());
    }

    /**
     * @param callable(): void $callback
     */
    public function add(Duration $duration, callable $callback): Cancel
    {
        $expiration = $this->now()->add(max($duration, ZERO));
        $delay = new Delay($expiration, $callback);
        $this->heap->insert($delay, $expiration->negate());

        return $delay;
    }

    public function tillNext(): ?Duration
    {
        while (!$this->heap->isEmpty()) {
            /** @var Delay $watcher */
            $watcher = $this->heap->top();

            if ($watcher->callback !== null) {
                return max(ZERO, $watcher->expiration->sub($this->now()));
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
