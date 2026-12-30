<?php

declare(strict_types=1);

namespace Thesis\Kafka\Exception;

use Thesis\Kafka\Exception;
use Thesis\Kafka\Protocol\ErrorCode;

/**
 * @api
 */
abstract class FatalTransaction extends Exception
{
    public function __construct(
        public readonly string $transactionalId,
        public readonly ?ErrorCode $errorCode,
        \Throwable $previous,
    ) {
        parent::__construct("Transaction '{$transactionalId}' failed. " . $previous->getMessage(), previous: $previous);
    }
}
