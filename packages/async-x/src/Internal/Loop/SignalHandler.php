<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

/**
 * @internal
 */
final class SignalHandler
{
    public int $subscriptions = 0;

    /**
     * @param positive-int $signal
     * @param \Closure(int): void $callback
     */
    public function __construct(
        public readonly int $signal,
        public readonly \Closure $callback,
    ) {}
}
