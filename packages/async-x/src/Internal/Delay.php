<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

/**
 * @internal
 */
final class Delay implements Cancel
{
    /**
     * @param ?callable(): void $callback
     */
    public function __construct(
        public private(set) mixed $callback,
    ) {}

    public function cancel(): void
    {
        $this->callback = null;
    }
}
