<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

/**
 * @internal
 * @phpstan-sealed Main|Task
 */
interface Scope
{
    public function waitFor(Suspension $suspension): void;
}
