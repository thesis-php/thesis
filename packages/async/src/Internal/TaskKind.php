<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

/**
 * @internal
 */
enum TaskKind
{
    // async(), timeout() and timeoutOr() throw to their caller after joining the group.
    case Call;
    case ShieldedCall;
    case Child;
    case Daemon;
}
