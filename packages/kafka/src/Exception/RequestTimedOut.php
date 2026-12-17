<?php

declare(strict_types=1);

namespace Thesis\Kafka\Exception;

use Thesis\Async\TimedOut;
use Thesis\Kafka\NetworkException;
use function Thesis\Time\formatDuration;

/**
 * A request got no answer within its time limit, also on the last attempt.
 * The previous exception holds the time limit.
 *
 * @api
 */
final class RequestTimedOut extends NetworkException
{
    public function __construct(TimedOut $previous)
    {
        $limit = formatDuration($previous->timeout);

        parent::__construct("The request got no answer in {$limit}.", previous: $previous);
    }
}
