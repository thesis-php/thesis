<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

/**
 * Coordinates one wait between a caller and the code that wakes it.
 * For example, delay() registers a timer with this suspension and then calls suspend().
 * When the timer expires, it calls wake(). The event loop decides when the caller runs again.
 *
 * Each wait gets its own suspension. Leaving suspend() clears the fiber reference, so a wake
 * still in the queue cannot resume the same fiber during a later wait.
 *
 * @internal
 */
final class Suspension
{
    /**
     * Stream and timer registrations must keep their fibers alive, even across collection.
     * Store those fibers outside the loop's object graph so polling cannot reach every waiting stack.
     * Other waits can become unreachable as a cycle and must stay collectible.
     *
     * @var array<int, \Fiber<*, *, *, *>>
     */
    private static array $loopFibers = [];

    public int $id {
        get => spl_object_id($this);
    }

    /**
     * A direct worker or a link to the set owned by the synchronous caller.
     */
    private \Fiber|\WeakReference|null $fiber = null;

    public function restore(\Fiber $worker): void
    {
        $this->fiber = $worker;
    }

    private bool $isFinished = false;

    public function __construct(
        private ?Task $target = null,
        private readonly bool $loopWait = false,
    ) {}

    /**
     * Waits for this suspension to finish. A wake received before this call makes it return immediately.
     * In {main}, the caller drives the event loop until it observes isFinished.
     */
    public function suspend(?\WeakReference $workers = null): void
    {
        if ($this->isFinished) {
            return;
        }

        $this->fiber = \Fiber::getCurrent();

        try {
            if ($this->fiber === null) {
                LOOP->runUntil(fn() => $this->isFinished);
            } else {
                if ($this->loopWait) {
                    self::$loopFibers[$this->id] = $this->fiber;
                    $this->fiber = null;
                } elseif ($workers?->get() !== null) {
                    $workers->get()[$this] = $this->fiber;
                    $this->fiber = $workers;
                }

                Tracer::$active?->taskSuspended($this->target);
                $this->target = null;

                try {
                    \Fiber::suspend();
                } finally {
                    Tracer::$active?->taskResumed();
                }
            }
        } finally {
            $this->isFinished = true;

            if ($this->loopWait) {
                unset(self::$loopFibers[$this->id]);
            } else {
                if ($this->fiber instanceof \WeakReference) {
                    unset($this->fiber->get()[$this]);
                }
                $this->fiber = null;
            }
        }
    }

    /**
     * Called by the event loop when it takes this suspension from the ready queue.
     * A checkpoint queues the suspension directly, so this method also marks it finished.
     * An ordinary wake has already set that flag in wake(). In both cases the waiting fiber runs now.
     */
    public function resumeFiber(): void
    {
        $this->isFinished = true;
        if ($this->fiber instanceof \WeakReference) {
            $this->fiber->get()[$this]->resume();
        } else {
            ($this->fiber ?? self::$loopFibers[$this->id] ?? null)?->resume();
        }
    }

    /**
     * Signals that the caller can continue. The first signal marks the wait finished and,
     * if a fiber is waiting, queues it for the event loop. Further signals have no effect.
     */
    public function wake(): bool
    {
        if ($this->isFinished) {
            return false;
        }

        if ($this->fiber !== null || isset(self::$loopFibers[$this->id])) {
            LOOP->queue($this);
        }

        $this->isFinished = true;

        return true;
    }
}
