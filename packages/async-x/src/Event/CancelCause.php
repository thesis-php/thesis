<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Event;

/**
 * @api
 */
enum CancelCause
{
    case Handle;
    case CancelChildren;
    case Parent;
    case Deadline;
    case DaemonsAfterTasks;
}
