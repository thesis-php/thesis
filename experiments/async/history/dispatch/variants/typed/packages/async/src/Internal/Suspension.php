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
     * @var ?\Fiber<*, *, *, *>
     */
    private ?\Fiber $fiber = null;

    /**
     * @var ?\WeakReference<\SplObjectStorage<self|Task, Steps|\Fiber<*, *, *, *>>>
     */
    private ?\WeakReference $workers = null;

    private bool $isFinished = false;

    public function __construct(
        private ?Task $target = null,
    ) {}

    /**
     * @param ?\WeakReference<\SplObjectStorage<self|Task, Steps|\Fiber<*, *, *, *>>> $workers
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
                $this->fiber = $fiber;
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
            $this->fiber = null;
        }
    }

    /**
     * Keep an interrupted tree alive through its normal object references.
     *
     * @param \Fiber<*, *, *, *> $worker
     */
    public function restore(\Fiber $worker): void
    {
        $this->fiber = $worker;
        $this->workers = null;
    }

    public function resumeFiber(): void
    {
        $this->isFinished = true;
        $worker = $this->fiber ?? $this->workers?->get()[$this] ?? null;
        \assert($worker === null || $worker instanceof \Fiber);
        $worker?->resume();
    }

    /**
     * A step has no suspended worker. Its next turn may run on any free worker.
     */
    public function park(Task $task): void
    {
        if ($this->isFinished) {
            LOOP->queue($task);

            return;
        }
        $this->target = $task;
        $this->parked = true;
    }

    private bool $parked = false;

    public function wake(): bool
    {
        if ($this->isFinished) {
            return false;
        }

        if ($this->parked) {
            \assert($this->target !== null);
            LOOP->queue($this->target);
            $this->target = null;
        } elseif ($this->fiber !== null || $this->workers !== null) {
            LOOP->queue($this);
        }
        $this->isFinished = true;

        return true;
    }
}
