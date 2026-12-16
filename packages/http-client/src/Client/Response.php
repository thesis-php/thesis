<?php

declare(strict_types=1);

namespace Thesis\Http\Client;

use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Http\Status;
use const Thesis\Http\EMPTY_BODY;
use const Thesis\Http\EMPTY_HEADERS;

/**
 * @api
 * @phpstan-import-type HeadersInput from Headers
 * @phpstan-import-type StatusCode from Status
 */
final class Response
{
    public readonly Headers $headers;

    private readonly Internal\ResponseBody $responseBody;

    public ResponseBody $body {
        get => $this->responseBody;
    }

    /**
     * @param StatusCode $status
     * @param HeadersInput $headers
     * @throws \ValueError if a header name or value is invalid
     */
    public function __construct(
        public readonly int $status,
        array|Headers $headers = EMPTY_HEADERS,
        BodyReader $body = EMPTY_BODY,
    ) {
        $this->headers = Headers::from($headers);
        $this->responseBody = new Internal\ResponseBody($body);
    }
}
