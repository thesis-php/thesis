<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Time\Duration;
use const Thesis\Time\ZERO;

/**
 * @internal
 */
final class VirtualClock
{
    public private(set) Duration $now = ZERO;

    public function jumpTo(Duration $deadline): void
    {
        $this->now = max($this->now, $deadline);
    }
}
