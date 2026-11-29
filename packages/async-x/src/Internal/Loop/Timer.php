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
     * @var (\Closure(): void)|Suspension|null
     */
    public null|\Closure|Suspension $callback;

    /**
     * @param Suspension|(callable(): void) $callback
     */
    public function __construct(
        public readonly Duration $expiration,
        callable|Suspension $callback,
    ) {
        $this->callback = $callback instanceof Suspension ? $callback : $callback(...);
    }
}
