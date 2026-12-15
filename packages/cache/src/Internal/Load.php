<?php

declare(strict_types=1);

namespace Thesis\Cache\Internal;

use Thesis\Async\Mutex;

/**
 * @internal
 */
final class Load
{
    /**
     * @var non-negative-int callers holding or waiting for this key
     */
    public int $users = 0;

    public function __construct(
        public readonly Mutex $mutex = new Mutex(),
    ) {}
}
