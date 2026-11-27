<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Time\Duration;
use function Thesis\Time\zero;

/**
 * @internal
 */
final readonly class Clock
{
    /**
     * @var \SplMinHeap<array{Duration, Delay}>
     */
    private \SplMinHeap $heap;

    public function __construct()
    {
        $this->heap = new
        /**
         * @extends \SplMinHeap<array{Duration, Delay}>
         */
        class extends \SplMinHeap {
            protected function compare(mixed $value1, mixed $value2): int
            {
                return $value2[0] <=> $value1[0];
            }
        };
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
        $delay = new Delay($callback);

        $this->heap->insert([
            $this->now()->add(max($duration, zero())),
            $delay,
        ]);

        return $delay;
    }

    public function tillNext(): ?Duration
    {
        while (!$this->heap->isEmpty()) {
            [$expiration, $watcher] = $this->heap->top();

            if ($watcher->callback !== null) {
                return max(zero(), $expiration->sub($this->now()));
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
            [$expiration, $watcher] = $this->heap->top();

            // A callback can add a timer at the same clock reading as this turn.
            if ($expiration >= $now) {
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
