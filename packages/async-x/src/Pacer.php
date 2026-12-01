<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Thesis\AsyncX\Internal\Loop;

/**
 * Call pace() before an operation to yield once this source has used its budget for the current tick.
 *
 * @api
 */
final readonly class Pacer
{
    /**
     * @var \WeakMap<Loop, array{non-empty-string, positive-int}> last tick and operations counted in each loop
     */
    private \WeakMap $counts;

    /**
     * @param positive-int $perTick number of operations that may start immediately in one tick
     */
    public function __construct(
        private int $perTick,
    ) {
        $this->counts = new \WeakMap();
    }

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
        $loop = Loop::get();
        $tick = $loop->currentTick;
        [$previousTick, $used] = $this->counts[$loop] ?? [$tick, 0];

        if ($previousTick !== $tick) {
            $used = 0;
        }

        if ($used >= $this->perTick) {
            return false;
        }

        $this->counts[$loop] = [$tick, $used + 1];

        return true;
    }

    public function __clone()
    {
        $this->counts = new \WeakMap();
    }
}
