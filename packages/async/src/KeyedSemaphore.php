<?php

declare(strict_types=1);

namespace Thesis\Async;

use Thesis\Async\Internal\PermitPools;

/**
 * Grants permits in arrival order per key in this process. PHP array keys 1 and '1' share a permit pool.
 * Drops the key once all its permits have been returned.
 *
 * @api
 * @phpstan-sealed KeyedMutex
 */
class KeyedSemaphore
{
    protected readonly PermitPools $pools;

    /**
     * @param positive-int $permits per key
     */
    public function __construct(int $permits)
    {
        $this->pools = new PermitPools($permits);
    }

    /**
     * Follows {@see Semaphore::acquire()} for this key, including its cancellation rules.
     *
     * @throws Cancelled if the calling task was cancelled while waiting
     * @throws Deadlock if a top-level wait has no work left that can release a permit for this key
     */
    final public function acquire(int|string $key): Lock
    {
        return $this->pools->forKey($key)->acquire();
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
        return $this->pools->forKey($key)->synchronized($fn);
    }

    private function __clone() {}
}
