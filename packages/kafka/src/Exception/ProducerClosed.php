<?php

declare(strict_types=1);

namespace Thesis\Kafka\Exception;

use Thesis\Kafka\Exception;
use Thesis\Kafka\Producer;

/**
 * The producer was closed: it takes no new records, and a record that it had not delivered yet
 * when {@see Producer::close()} gave up waiting fails with it.
 *
 * @api
 */
final class ProducerClosed extends Exception
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('The producer is closed.', previous: $previous);
    }
}
