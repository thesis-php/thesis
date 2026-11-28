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
        public readonly Duration $expiration,
        public private(set) mixed $callback,
    ) {}

    public function cancel(): void
    {
        $this->callback = null;
    }
}
