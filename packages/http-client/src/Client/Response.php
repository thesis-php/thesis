<?php

declare(strict_types=1);

namespace Thesis\Http\Client;

use Thesis\Async\Cancelled;
use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Http\Status;
use Thesis\Io\ConcurrentRead;
use Thesis\Io\IoException;
use function Thesis\Http\Internal\collectBody;
use const Thesis\Http\DEFAULT_BUFFER_LIMIT;
use const Thesis\Http\EMPTY_BODY;
use const Thesis\Http\EMPTY_HEADERS;

/**
 * @api
 * @phpstan-import-type HeadersInput from Headers
 * @phpstan-import-type StatusCode from Status
 */
final readonly class Response
{
    public Headers $headers;

    /**
     * @param StatusCode $status
     * @param HeadersInput $headers
     * @throws \ValueError if a header name or value is invalid
     */
    public function __construct(
        public int $status,
        array|Headers $headers = EMPTY_HEADERS,
        public BodyReader $body = EMPTY_BODY,
    ) {
        $this->headers = Headers::normalize($headers);
    }

    /**
     * Collects the remaining decoded bytes. A read failure, cancellation or overflow closes the body.
     * An overlapping read leaves the pending read and the body open.
     *
     * @param non-negative-int $limit
     * @throws \OverflowException if the remaining payload exceeds the limit
     * @throws IoException if reading or decoding the response body fails
     * @throws ConcurrentRead if a read is already in progress
     * @throws Cancelled if cancellation interrupts the read
     */
    public function readBytes(int $limit = DEFAULT_BUFFER_LIMIT): string
    {
        try {
            return collectBody($this->body, $limit);
        } catch (ConcurrentRead $error) {
            throw $error;
        } catch (\Throwable $error) {
            $this->body->close();

            throw $error;
        }
    }

    /**
     * Reads the remaining bytes with readBytes() before decoding JSON.
     *
     * @param int<1, 2147483647> $depth
     * @param non-negative-int $limit
     * @throws \JsonException if decoding fails
     * @throws \OverflowException if the remaining payload exceeds the limit
     * @throws IoException if reading or decoding the response body fails
     * @throws ConcurrentRead if a read is already in progress
     * @throws Cancelled if cancellation interrupts the read
     */
    public function readJson(
        bool $associative = true,
        int $depth = 512,
        int $flags = 0,
        int $limit = DEFAULT_BUFFER_LIMIT,
    ): mixed {
        return json_decode($this->readBytes($limit), $associative, $depth, $flags | JSON_THROW_ON_ERROR);
    }
}
