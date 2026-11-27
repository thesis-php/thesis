<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

/**
 * @internal
 */
enum State
{
    case Pending;
    case Succeeded;
    case Failed;
}
