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
     * @var ?\WeakReference<\SplObjectStorage<self, \Fiber<*, *, *, *>>>
     */
    private ?\WeakReference $workers = null;

    private bool $isFinished = false;

    public function __construct(
        private ?Task $target = null,
    ) {}

    /**
     * @param ?\WeakReference<\SplObjectStorage<self, \Fiber<*, *, *, *>>> $workers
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
        ($this->fiber ?? $this->workers?->get()[$this] ?? null)?->resume();
    }

    public function wake(): bool
    {
        if ($this->isFinished) {
            return false;
        }

        if ($this->fiber !== null || $this->workers !== null) {
            $fiber = $this->fiber ?? $this->workers?->get()[$this] ?? null;
            if ($fiber?->isSuspended()) {
                $this->resumeFiber();
                return true;
            }
            LOOP->queue($this);
        }
        $this->isFinished = true;

        return true;
    }
}
