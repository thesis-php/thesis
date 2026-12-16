<?php

declare(strict_types=1);

namespace Thesis\Async;

use Thesis\Async\Internal\PermitPool;

/**
 * Limits concurrent holders in this process. A cancelled waiter passes its permit to the next waiter in FIFO order.
 *
 * @api
 * @phpstan-sealed Mutex
 */
class Semaphore
{
    protected readonly PermitPool $pool;

    /**
     * @var ?FiberLocal<bool>
     */
    private ?FiberLocal $held = null;

    /**
     * @param positive-int $permits
     */
    public function __construct(int $permits)
    {
        $this->pool = new PermitPool($permits);
    }

    /**
     * Takes a free permit without checking cancellation. A cancelled wait consumes no permit.
     *
     * @throws Cancelled if the calling task was cancelled while waiting
     * @throws Deadlock if a top-level wait has no work left that can release a permit
     */
    final public function acquire(): Lock
    {
        return $this->pool->acquire();
    }

    /**
     * Holds a permit until $fn returns or throws. Nested calls in the same fiber reuse the permit.
     * If $fn throws, the same exception reaches the caller.
     *
     * @template T
     * @param callable(): T $fn
     * @param-immediately-invoked-callable $fn
     * @return T
     * @throws Cancelled if cancellation interrupts the wait for a permit
     * @throws Deadlock if a top-level wait has no work left that can release a permit
     */
    final public function synchronized(callable $fn): mixed
    {
        $held = $this->held ??= new FiberLocal(false);

        if ($held->get()) {
            return $fn();
        }

        $lock = $this->acquire();

        try {
            return $held->with(true, $fn);
        } finally {
            $lock->release();
        }
    }

    private function __clone() {}
}
