<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Thesis\AsyncX\Internal\Suspension;
use function Thesis\AsyncX\Internal\scope;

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
    private array $suspensions = [];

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
            $this->suspensions[$suspension->id] = $suspension;
            $acquired = false;

            try {
                $scope->waitFor($suspension);
                $acquired = true;
            } finally {
                if (\array_key_exists($suspension->id, $this->suspensions)) {
                    unset($this->suspensions[$suspension->id]);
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
        $id = array_key_first($this->suspensions);

        if ($id !== null) {
            $suspension = $this->suspensions[$id];
            unset($this->suspensions[$id]);
            $suspension->wake();

            return;
        }

        ++$this->available;
    }

    private function __clone() {}
}
