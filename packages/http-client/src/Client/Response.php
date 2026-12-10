<?php

declare(strict_types=1);

namespace Thesis\Http\Client;

use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use const Thesis\Http\EMPTY_BODY;
use const Thesis\Http\EMPTY_HEADERS;

/**
 * @api
 * @phpstan-import-type HeadersInput from Headers
 */
final readonly class Response
{
    public Headers $headers;

    /**
     * @param int<100, 999> $status
     * @param HeadersInput $headers
     */
    public function __construct(
        public int $status,
        array|Headers $headers = EMPTY_HEADERS,
        public BodyReader $body = EMPTY_BODY,
    ) {
        $this->headers = Headers::normalize($headers);
    }
}
