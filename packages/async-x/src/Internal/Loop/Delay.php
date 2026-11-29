<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Thesis\AsyncX\Internal\Cancel;
use Time\Duration;

/**
 * @internal
 */
final class Delay implements Cancel
{
    /**
     * @param ?callable(): void $callback
     */
    public function __construct(
        private ?Clock $clock,
        public readonly Duration $expiration,
        public private(set) mixed $callback,
    ) {}

    private function __clone() {}

    public function cancel(): void
    {
        $clock = $this->clock;
        $this->clock = null;
        $this->callback = null;
        $clock?->onTimerRemoved();
    }
}
