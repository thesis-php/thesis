<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

/**
 * One wait, one wake. A queued wake cannot resume a later wait.
 *
 * @internal
 */
final class Suspension
{
    public int $id {
        get => spl_object_id($this);
    }

    /**
     * @var null|Task|\Fiber<*, *, *, *>
     */
    private null|Task|\Fiber $continuation = null;

    /**
     * @var ?\WeakReference<\SplObjectStorage<self|Task, (\Closure(\Thesis\Async\Group): mixed)|\Fiber<*, *, *, *>>>
     */
    private ?\WeakReference $workers = null;

    private bool $isFinished = false;

    public function __construct(
        private ?Task $target = null,
    ) {}

    /**
     * @param ?\WeakReference<\SplObjectStorage<self|Task, (\Closure(\Thesis\Async\Group): mixed)|\Fiber<*, *, *, *>>> $workers
     */
    public function suspend(?\WeakReference $workers = null): void
    {
        if ($this->isFinished) {
            return;
        }

        try {
            /** @var ?\Fiber<*, *, *, *> */
            $fiber = \Fiber::getCurrent();

            if ($fiber === null) {
                LOOP->runUntil(fn() => $this->isFinished);

                return;
            }

            // Only a task that keeps this wait in its cancellation slot can lend
            // its worker to the outer join. Other waits must stay collectible.
            if ($workers?->get() !== null) {
                $workers->get()[$this] = $fiber;
                $this->workers = $workers;
            } else {
                $this->continuation = $fiber;
            }
            unset($fiber);

            Tracer::$active?->taskSuspended($this->target);
            $this->target = null;

            try {
                \Fiber::suspend();
            } finally {
                Tracer::$active?->taskResumed();
            }
        } finally {
            $this->isFinished = true;

            if ($this->workers !== null) {
                unset($this->workers->get()[$this]);
                $this->workers = null;
            }
            $this->continuation = null;
        }
    }

    /**
     * Keep an interrupted tree alive through its normal object references.
     *
     * @param \Fiber<*, *, *, *> $worker
     */
    public function restore(\Fiber $worker): void
    {
        $this->continuation = $worker;
        $this->workers = null;
    }

    public function resumeFiber(): void
    {
        $this->isFinished = true;
        $worker = $this->continuation ?? $this->workers?->get()[$this] ?? null;
        \assert($worker === null || $worker instanceof \Fiber);
        $worker?->resume();
    }

    /**
     * A parked task returns to the ready queue without reserving a worker.
     */
    public function park(Task $task): void
    {
        if ($this->isFinished) {
            LOOP->queue($task);

            return;
        }

        $this->continuation = $task;
    }

    public function wake(): bool
    {
        if ($this->isFinished) {
            return false;
        }

        if ($this->continuation instanceof Task) {
            LOOP->queue($this->continuation);
            $this->continuation = null;
        } elseif ($this->continuation !== null || $this->workers !== null) {
            LOOP->queue($this);
        }
        $this->isFinished = true;

        return true;
    }
}
