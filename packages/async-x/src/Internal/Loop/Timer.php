<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Time\Duration;

/**
 * @internal
 */
final class Timer
{
    /**
     * @var ?\Closure(): void
     */
    public ?\Closure $callback;

    /**
     * @param callable(): void $callback
     */
    public function __construct(
        public readonly Duration $expiration,
        callable $callback,
    ) {
        $this->callback = $callback(...);
    }
}
