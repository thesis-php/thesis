<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * The loop has a pending wait and no work, timer or stream that can complete it.
 *
 * @api
 */
final class Deadlock extends \LogicException
{
    public function __construct(string $message)
    {
        parent::__construct($message);
    }
}
