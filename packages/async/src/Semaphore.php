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

    private function __clone() {}
}
