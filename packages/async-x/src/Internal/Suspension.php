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

    private bool $finished = false;

    public function suspend(): void
    {
        if ($this->finished) {
            return;
        }

        $this->fiber = \Fiber::getCurrent();

        try {
            if ($this->fiber === null) {
                LOOP->run(fn() => $this->finished);
            } else {
                do {
                    \Fiber::suspend();
                    // @phpstan-ignore booleanNot.alwaysTrue (resume() can mark the wait ready in another fiber.)
                } while (!$this->finished);
            }
        } finally {
            $this->finished = true;
            $this->fiber = null;
        }
    }

    public function resume(): void
    {
        if ($this->finished) {
            return;
        }

        $this->finished = true;

        if ($this->fiber !== null) {
            LOOP->queue(function () {
                $this->fiber?->resume();
            });
        }
    }
}
