<?php

declare(strict_types=1);

namespace Thesis\Exceptionally;

/**
 * An unsuppressed deprecation, see AGENTS.md.
 */
function deprecate(string $message): void
{
    trigger_error($message, E_USER_DEPRECATED);
}
