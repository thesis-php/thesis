<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

/**
 * @internal
 */
enum Main implements Scope
{
    case Instance;

    #[\Override]
    public function waitFor(Suspension $suspension): void
    {
        $suspension->suspend();
    }
}
