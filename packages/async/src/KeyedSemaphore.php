<?php

declare(strict_types=1);

namespace Thesis\Async;

use Thesis\Async\Internal\PermitPool;

/**
 * Grants permits in arrival order per key in this process. PHP array keys 1 and '1' share a permit pool.
 * Drops the key once all its permits have been returned.
 *
 * @api
 * @phpstan-sealed KeyedMutex
 */
class KeyedSemaphore
{
    /**
     * @var array<array-key, PermitPool> keys in use
     */
    protected private(set) array $pools = [];

    /**
     * @var ?FiberLocal<array<array-key, true>>
     */
    private ?FiberLocal $heldKeys = null;

    /**
     * @param positive-int $permits per key
     */
    public function __construct(
        private readonly int $permits,
    ) {}

    /**
     * Follows {@see Semaphore::acquire()} for this key, including its cancellation rules.
     *
     * @throws Cancelled if the calling task was cancelled while waiting
     * @throws Deadlock if a top-level wait has no work left that can release a permit for this key
     */
    final public function acquire(int|string $key): Lock
    {
        $pool = $this->pools[$key] ??= new PermitPool($this->permits, $this, $key);

        return $pool->acquire();
    }

    /**
     * Holds a permit until $fn returns or throws. Nested calls in the same fiber reuse the permit for this key.
     * If $fn throws, the same exception reaches the caller.
     *
     * @template T
     * @param callable(): T $fn
     * @param-immediately-invoked-callable $fn
     * @return T
     * @throws Cancelled if cancellation interrupts the wait for a permit
     * @throws Deadlock if a top-level wait has no work left that can release a permit for this key
     */
    final public function synchronized(int|string $key, callable $fn): mixed
    {
        $held = $this->heldKeys;

        if ($held === null) {
            /** @var FiberLocal<array<array-key, true>> */
            $held = new FiberLocal([]);
            $this->heldKeys = $held;
        }

        $keys = $held->get();

        if (isset($keys[$key])) {
            return $fn();
        }

        $lock = $this->acquire($key);
        $keys[$key] = true;

        try {
            return $held->with($keys, $fn);
        } finally {
            $lock->release();
        }
    }

    /**
     * @internal
     */
    final public function forget(int|string $key): void
    {
        unset($this->pools[$key]);
    }

    private function __clone() {}
}
