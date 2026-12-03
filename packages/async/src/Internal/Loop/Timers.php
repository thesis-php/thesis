<?php

declare(strict_types=1);

namespace Thesis\Async\Internal\Loop;

use Thesis\Async\Internal\Suspension;
use Time\Duration;
use function Thesis\Async\Internal\nextWatcherId;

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

    /**
     * @var array<string, true>
     */
    private array $unreferenced = [];

    public bool $hasReferenced {
        get => \count($this->handlers) > \count($this->unreferenced);
    }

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
    public function add(Duration $deadline, \Closure|Suspension $onExpiry, bool $referenced = true): string
    {
        $id = nextWatcherId();
        $this->queue->insert(new Timer($id, $deadline), $deadline->negate());
        $this->handlers[$id] = $onExpiry;

        if (!$referenced) {
            // Only the number of entries is read. Both boolean values mark the timer as unreferenced.
            // @infection-ignore TrueValue
            $this->unreferenced[$id] = true;
        }

        return $id;
    }

    public function cancel(string $id): bool
    {
        if (!isset($this->handlers[$id])) {
            return false;
        }

        try {
            unset($this->unreferenced[$id], $this->handlers[$id]);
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
            // On a virtual clock a callback can keep adding timers due at exactly $now.
            $remaining = \count($this->handlers);

            while (($timer = $this->nextPending()) !== null && $timer->deadline <= $now && $remaining > 0) {
                --$remaining;
                \assert(isset($this->handlers[$timer->id]));
                $onExpiry = $this->handlers[$timer->id];
                unset($this->unreferenced[$timer->id], $this->handlers[$timer->id]);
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
