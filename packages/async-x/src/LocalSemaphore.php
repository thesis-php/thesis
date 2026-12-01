<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Thesis\AsyncX\Internal\Suspension;

/**
 * Grants permits in arrival order. A cancelled waiter passes its reserved permit to the next waiter.
 *
 * @api
 */
final class LocalSemaphore implements Semaphore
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
     * @param positive-int $permits
     */
    public function __construct(int $permits)
    {
        $this->available = $permits;
    }

    public function acquire(): Lock
    {
        // A free permit means nobody waits: release() returns a permit only when there is no one to hand it to.
        if ($this->available > 0) {
            --$this->available;
        } else {
            $caller = Internal\Task::current();

            $waiter = new Suspension();
            $this->waiters[$waiter->id] = $waiter;
            $acquired = false;

            try {
                Internal\Task::suspend($caller, $waiter);
                $acquired = true;
            } finally {
                if (\array_key_exists($waiter->id, $this->waiters)) {
                    unset($this->waiters[$waiter->id]);
                } elseif (!$acquired) {
                    // release() handed us a permit, but cancellation interrupted the wait.
                    $this->release();
                }
            }
        }

        return new Lock($this->release(...));
    }

    private function release(): void
    {
        $id = array_key_first($this->waiters);

        if ($id !== null) {
            $waiter = $this->waiters[$id];
            unset($this->waiters[$id]);
            $waiter->wake();

            return;
        }

        ++$this->available;
    }

    private function __clone() {}
}
