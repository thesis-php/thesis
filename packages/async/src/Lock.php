<?php

declare(strict_types=1);

namespace Thesis\Async;

use Thesis\Async\Internal\PermitPool;

/**
 * A semaphore permit that any fiber can release without waiting.
 *
 * @api
 */
final class Lock
{
    public bool $isReleased {
        get => $this->pool === null;
    }

    private ?PermitPool $pool;

    /**
     * @internal
     */
    public function __construct(PermitPool $pool)
    {
        $this->pool = $pool;
    }

    /**
     * @return bool true on the first release, false on subsequent calls
     */
    public function release(): bool
    {
        $pool = $this->pool;

        if ($pool === null) {
            return false;
        }

        $this->pool = null;
        $pool->release();

        return true;
    }

    public function __destruct()
    {
        $this->release();
    }

    private function __clone() {}
}
