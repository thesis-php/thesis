<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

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
    public static function cancellable(): self
    {
        $caller = Task::current();
        $caller?->throwIfCancelledUnlessShielded();

        return new self($caller);
    }

    /**
     * @var ?\Fiber<*, *, *, *>
     */
    private ?\Fiber $fiber = null;

    private ?Loop $loop = null;

    private bool $isFinished = false;

    public function __construct(
        private ?Task $caller = null,
    ) {}

    /**
     * Waits for this suspension to finish. A wake received before this call makes it return immediately.
     * If unrelated code resumes the fiber while this wait is pending, the fiber yields again.
     * In {main}, the caller drives the event loop until it observes isFinished.
     */
    public function suspend(): void
    {
        $caller = $this->caller;
        $this->caller = null;

        if ($caller === null || $caller->isShielded) {
            $this->waitForWake();

            return;
        }

        $caller->throwIfCancelledUnlessShielded();
        $caller->suspension = $this;

        try {
            $this->waitForWake();
            $caller->throwIfCancelledUnlessShielded();
        } finally {
            $caller->suspension = null;
        }
    }

    private function waitForWake(): void
    {
        if ($this->isFinished) {
            return;
        }

        $this->fiber = \Fiber::getCurrent();
        $this->loop = Loop::get();

        try {
            if ($this->fiber === null) {
                $this->loop->runUntil(fn() => $this->isFinished);
            } else {
                do {
                    \Fiber::suspend();
                    // @phpstan-ignore booleanNot.alwaysTrue (wake() can mark the wait ready in another fiber.)
                } while (!$this->isFinished);
            }
        } finally {
            $this->isFinished = true;
            $this->fiber = null;
            $this->loop = null;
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
        $this->fiber?->resume();
    }

    /**
     * Signals that the caller can continue. The first signal marks the wait finished and,
     * if a fiber is waiting, queues it for the event loop. Further signals have no effect.
     */
    public function wake(): void
    {
        if ($this->isFinished) {
            return;
        }

        $this->isFinished = true;

        if ($this->fiber !== null) {
            $this->loop?->queue($this);
        }
    }
}
