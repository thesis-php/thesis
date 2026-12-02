<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Thesis\AsyncX\Internal\Suspension;
use Time\Duration;
use function Thesis\AsyncX\Internal\nextWatcherId;

/**
 * @internal
 */
final class Timers
{
    private const int MIN_COMPACTION_SIZE = 64;

    /**
     * @var \SplPriorityQueue<Duration, Timer>
     */
    private \SplPriorityQueue $queue;

    /**
     * @var array<string, (\Closure(): void)|Suspension>
     */
    private array $handlers = [];

    public bool $hasEntries {
        get => !$this->queue->isEmpty();
    }

    public function __construct()
    {
        $this->queue = new \SplPriorityQueue();
    }

    /**
     * @param (\Closure(): void)|Suspension $onExpiry
     */
    public function add(Duration $deadline, \Closure|Suspension $onExpiry): string
    {
        $id = nextWatcherId();
        $this->queue->insert(new Timer($id, $deadline), $deadline->negate());
        $this->handlers[$id] = $onExpiry;

        return $id;
    }

    public function cancel(string $id): bool
    {
        if (!isset($this->handlers[$id])) {
            return false;
        }

        try {
            unset($this->handlers[$id]);
        } finally {
            $this->compactIfNeeded();
        }

        return true;
    }

    public function nextDeadline(): ?Duration
    {
        return $this->nextPending()?->deadline;
    }

    public function runDue(Duration $now): void
    {
        try {
            while (($timer = $this->nextPending()) !== null && $timer->deadline <= $now) {
                \assert(isset($this->handlers[$timer->id]));
                $onExpiry = $this->handlers[$timer->id];
                unset($this->handlers[$timer->id]);
                $this->queue->extract();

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

            unset($this->handlers[$timer->id]);
        }
    }

    private function nextPending(): ?Timer
    {
        while (!$this->queue->isEmpty()) {
            /** @var Timer */
            $timer = $this->queue->top();

            if (isset($this->handlers[$timer->id])) {
                return $timer;
            }

            $this->queue->extract();
        }

        return null;
    }

    private function compactIfNeeded(): void
    {
        // Compact when the heap exceeds the minimum size and cancelled timers outnumber active timers.
        if ($this->queue->count() <= max(self::MIN_COMPACTION_SIZE, 2 * \count($this->handlers))) {
            return;
        }

        $old = $this->queue;
        $this->queue = new \SplPriorityQueue();

        foreach ($old as $timer) {
            if (isset($this->handlers[$timer->id])) {
                $this->queue->insert($timer, $timer->deadline->negate());
            }
        }
    }

    private function __clone() {}
}
