<?php

declare(strict_types=1);

namespace Thesis\Async;

use Time\Duration;

/**
 * @api
 */
final class TimedOut extends \RuntimeException
{
    public function __construct(
        public readonly Duration $timeout,
        ?Cancelled $cancellation = null,
    ) {
        parent::__construct(previous: $cancellation);
    }
}
