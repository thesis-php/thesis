<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Thesis\AsyncX\Internal\Suspension;
use Time\Duration;

/**
 * @internal
 */
final class Timer
{
    /**
     * @param (\Closure(): void)|Suspension|null $callback
     */
    public function __construct(
        public readonly Duration $expiration,
        public null|\Closure|Suspension $callback,
    ) {}
}
