<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

/**
 * @internal
 */
enum Main
{
    case Instance;

    public function waitFor(Suspension $suspension): void
    {
        $suspension->suspend();
    }
}
