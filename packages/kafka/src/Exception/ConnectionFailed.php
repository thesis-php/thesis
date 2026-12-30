<?php

declare(strict_types=1);

namespace Thesis\Kafka\Exception;

use Thesis\Kafka\Config\Endpoint;
use Thesis\Kafka\NetworkException;

/**
 * @api
 */
final class ConnectionFailed extends NetworkException
{
    public function __construct(
        public readonly Endpoint $endpoint,
        \Throwable $cause,
    ) {
        $reason = $cause->getMessage() === '' ? $cause::class : $cause->getMessage();

        parent::__construct("Unable to connect to {$endpoint}: {$reason}", previous: $cause);
    }
}
