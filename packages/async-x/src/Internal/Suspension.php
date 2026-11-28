<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

/**
 * One suspension of the current fiber.
 *
 * @internal
 */
final class Suspension
{
    public static function forCurrentFiber(): ?self
    {
        $fiber = \Fiber::getCurrent();

        return $fiber === null ? null : new self($fiber);
    }

    /**
     * @param ?\Fiber<*, *, *, *> $fiber
     */
    private function __construct(
        private ?\Fiber $fiber,
    ) {}

    public function suspend(): void
    {
        try {
            \Fiber::suspend();
        } finally {
            $this->fiber = null;
        }
    }

    public function resume(): void
    {
        if ($this->fiber !== null) {
            $waitingFiber = $this->fiber;
            $this->fiber = null;
            $waitingFiber->resume();
        }
    }
}
