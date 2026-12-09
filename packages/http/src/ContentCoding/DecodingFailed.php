<?php

declare(strict_types=1);

namespace Thesis\Http\ContentCoding;

use Thesis\Http\Status;
use Thesis\Io\IoException;

/**
 * @api
 */
final class DecodingFailed extends IoException
{
    /**
     * @param 400|413 $status
     */
    public function __construct(
        string $message,
        public readonly int $status = Status::BAD_REQUEST,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
