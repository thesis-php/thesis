<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use const Thesis\AsyncX\Internal\LOOP;

/**
 * Call pace() before an operation to yield once this source has used its budget for the current tick.
 *
 * @api
 */
final class Pacer
{
    private ?string $lastTick = null;

    private int $used = 0;

    /**
     * @param positive-int $perTick number of operations that may start immediately in one tick
     */
    public function __construct(
        private readonly int $perTick,
    ) {}

    /**
     * Checks cancellation only when yielding, before the caller starts its operation.
     */
    public function pace(): void
    {
        if (!$this->tryPace()) {
            checkpoint();
            // Spend a slot in the new tick if other callers have left one.
            $this->tryPace();
        }
    }

    /**
     * Counts an operation if it can start immediately. Returns false when the budget is spent.
     * Never yields or checks cancellation.
     */
    public function tryPace(): bool
    {
        $tick = LOOP->tickId;

        if ($this->lastTick !== $tick) {
            $this->lastTick = $tick;
            $this->used = 0;
        }

        if ($this->used >= $this->perTick) {
            return false;
        }

        ++$this->used;

        return true;
    }

    public function __clone()
    {
        $this->lastTick = null;
    }
}
