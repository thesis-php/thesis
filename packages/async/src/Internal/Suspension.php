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

    public private(set) bool $isDone = false;

    public function suspend(?Task $target = null, bool $cancellable = false): void
    {
        if ($this->isDone) {
            return;
        }

        try {
            /** @var ?\Fiber<*, *, *, *> */
            $fiber = \Fiber::getCurrent();

            if ($fiber === null) {
                LOOP->runUntil($this);

                return;
            }

            // Only cancellable waits have a task holding the suspension until wake.
            if ($cancellable && Loop::$parked !== null) {
                Loop::$parked[$this] = $fiber;
            } else {
                $this->fiber = $fiber;
            }
            unset($fiber);

            Tracer::$active?->taskSuspended($target);

            try {
                \Fiber::suspend();
            } finally {
                Tracer::$active?->taskResumed();
            }
        } finally {
            $this->isDone = true;

            if ($this->fiber !== null) {
                $this->fiber = null;
            } elseif (Loop::$parked !== null) {
                unset(Loop::$parked[$this]);
            }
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
    }

    public function resumeFiber(): void
    {
        $this->isDone = true;
        // Either the suspension or the loop owns the worker, never both.
        // @infection-ignore Coalesce
        ($this->fiber ?? Loop::$parked[$this] ?? null)?->resume();
    }

    public function wake(): bool
    {
        if ($this->isDone) {
            return false;
        }

        $this->isDone = true;

        if ($this->fiber !== null || isset(Loop::$parked[$this])) {
            LOOP->queue($this);
        }

        return true;
    }
}
