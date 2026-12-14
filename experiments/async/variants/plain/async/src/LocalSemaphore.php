<?php

declare(strict_types=1);

namespace Thesis\Async;

use Thesis\Async\Internal\Suspension;
use function Thesis\Async\Internal\dequeue;
use function Thesis\Async\Internal\scope;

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
     * @var array<int, true> permits handed to waiters that have yet to resume
     */
    private array $reserved = [];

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
            $scope = scope();

            $suspension = new Suspension();
            $id = $suspension->id;
            $this->waiters[$id] = $suspension;

            try {
                $scope->waitFor($suspension);
                unset($this->reserved[$id]);
            } finally {
                unset($this->waiters[$id]);

                if (isset($this->reserved[$id])) {
                    unset($this->reserved[$id]);
                    $this->release();
                }
            }
        }

        return new Lock($this->release(...));
    }

    private function release(): void
    {
        while (($waiter = dequeue($this->waiters)) !== null) {
            if ($waiter->wake()) {
                // Only membership is read. isset() also finds false.
                // @infection-ignore TrueValue
                $this->reserved[$waiter->id] = true;

                return;
            }
        }

        ++$this->available;
    }

    private function __clone() {}
}
