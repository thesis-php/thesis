<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Event;

/**
 * @api
 */
enum Outcome
{
    case Returned;
    case Failed;
    case Cancelled;
}
