<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Thesis\Async\Lock;

/**
 * @internal
 */
final class PermitPool
{
    /**
     * @var non-negative-int
     */
    private int $available;

    /**
     * @var array<int, Suspension>
     */
    private array $waiters = [];

    /**
     * @var array<int, true> permits handed to waiters that have yet to resume
     */
    private array $reserved = [];

    /**
     * @var array<int, true> fibers inside synchronized() on this pool
     */
    private array $holders = [];

    public bool $isLocked {
        get => $this->available === 0;
    }

    /**
     * @param positive-int $permits
     */
    public function __construct(
        private readonly int $permits,
        private readonly ?PermitPools $owner = null,
        private readonly null|int|string $key = null,
    ) {
        $this->available = $permits;
    }

    public function acquire(): Lock
    {
        $this->take();

        return new Lock($this);
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @param-immediately-invoked-callable $fn
     * @return T
     */
    public function synchronized(callable $fn): mixed
    {
        // Keeping the fiber itself across the callback would keep a suspended stack alive.
        $id = spl_object_id(fiberKey());

        if (isset($this->holders[$id])) {
            return $fn();
        }

        $this->take();
        // Only membership matters. isset() also finds false.
        // @infection-ignore TrueValue
        $this->holders[$id] = true;

        try {
            return $fn();
        } finally {
            unset($this->holders[$id]);
            $this->release();
        }
    }

    private function take(): void
    {
        // A free permit means nobody waits. release() tries waiting callers first.
        if ($this->available > 0) {
            --$this->available;

            return;
        }

        $scope = scope();
        $suspension = new Suspension();
        $id = $suspension->id;
        $this->waiters[$id] = $suspension;

        try {
            $scope->waitFor($suspension);
            unset($this->reserved[$id]);
        } finally {
            unset($this->waiters[$id]);

            // Cancellation after handover must pass the reserved permit on.
            if (isset($this->reserved[$id])) {
                unset($this->reserved[$id]);
                $this->release();
            }
        }
    }

    public function release(): void
    {
        while ($this->waiters !== []) {
            $waiter = dequeue($this->waiters);
            \assert($waiter !== null);

            if ($waiter->wake()) {
                // Only membership is read. isset() also finds false.
                // @infection-ignore TrueValue
                $this->reserved[$waiter->id] = true;

                return;
            }
        }

        if (++$this->available === $this->permits && $this->owner !== null) {
            \assert($this->key !== null);
            $this->owner->forget($this->key);
        }
    }
}
