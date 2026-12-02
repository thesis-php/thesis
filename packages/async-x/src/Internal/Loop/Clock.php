<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Time\Duration;

/**
 * @internal
 */
interface Clock
{
    public function now(): Duration;

    public function burnCpu(Duration $duration): void;

    /**
     * @param \Closure(Duration): bool $pollEvents
     */
    public function waitUntil(Duration $deadline, \Closure $pollEvents): void;
}
