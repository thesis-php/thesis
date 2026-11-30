<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Time\Duration;

/**
 * @internal
 */
final class VirtualClock
{
    public function __construct(
        public private(set) Duration $now,
    ) {}

    public function jumpTo(Duration $deadline): void
    {
        $this->now = max($this->now, $deadline);
    }
}
