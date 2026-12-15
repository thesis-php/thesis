<?php

declare(strict_types=1);

namespace Thesis\Async\Channel;

use Thesis\Async\Channel;

/**
 * Thrown by {@see Channel::send()} once the channel is closed,
 * and by {@see Channel::receive()} once it is closed and every buffered value has been received.
 *
 * Closing normally signals the end of the stream of values. If the sender supplies a reason,
 * receivers get that exception directly and senders get it as the previous exception.
 *
 * @api
 */
final class Closed extends \RuntimeException
{
    /**
     * @internal
     */
    public function __construct(?\Throwable $reason = null)
    {
        parent::__construct('The channel is closed.', previous: $reason);
    }
}
