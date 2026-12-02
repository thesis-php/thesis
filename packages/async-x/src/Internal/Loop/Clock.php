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

    public function pollTimeout(Duration $deadline): Duration;

    public function onIdle(Duration $deadline): void;
}
