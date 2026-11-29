<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

/**
 * One wait in a fiber or {main}.
 *
 * @internal
 */
final class Suspension
{
    /**
     * @var ?\Fiber<*, *, *, *>
     */
    private ?\Fiber $fiber = null;

    public private(set) bool $isFinished = false;

    public function suspend(): void
    {
        if ($this->isFinished) {
            return;
        }

        $this->fiber = \Fiber::getCurrent();

        try {
            if ($this->fiber === null) {
                LOOP->run($this);
            } else {
                do {
                    \Fiber::suspend();
                    // @phpstan-ignore booleanNot.alwaysTrue (resume() can mark the wait ready in another fiber.)
                } while (!$this->isFinished);
            }
        } finally {
            $this->isFinished = true;
            $this->fiber = null;
        }
    }

    public function finishCheckpoint(): void
    {
        if (!$this->isFinished) {
            $this->isFinished = true;
            $this->fiber?->resume();
        }
    }

    public function resumeFiber(): void
    {
        $this->fiber?->resume();
    }

    public function resume(): void
    {
        if ($this->isFinished) {
            return;
        }

        $this->isFinished = true;

        if ($this->fiber !== null) {
            LOOP->queue($this);
        }
    }
}
