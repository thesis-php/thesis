<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Thesis\Async\Cancelled;
use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Io\IoException;
use const Thesis\Http\DEFAULT_BUFFER_LIMIT;

/**
 * The decoded payload of one server request. Only one consumer can claim it.
 * A failed or cancelled read through this interface closes the reader and keeps the body claimed.
 *
 * @api
 * @phpstan-sealed Internal\RequestBody
 * @extends \IteratorAggregate<int, non-empty-string>
 * @phpstan-import-type QueryParams from Request
 */
interface RequestBody extends \IteratorAggregate
{
    /**
     * True as soon as a read, drain(), getIterator(), takeReader() or Request::echo() claims the body,
     * even before the first byte is read. Stays true on failure.
     */
    public bool $isClaimed { get; }

    /**
     * @param non-negative-int $limit maximum decoded bytes to collect
     * @throws \LogicException if the body was already claimed
     * @throws \OverflowException if the payload exceeds the limit
     * @throws IoException if reading or decoding the body fails
     * @throws Cancelled if cancellation interrupts the read
     */
    public function readBytes(int $limit = DEFAULT_BUFFER_LIMIT): string;

    /**
     * Claims the body before decoding JSON, even if decoding fails.
     *
     * @param int<1, 2147483647> $depth
     * @param non-negative-int $limit maximum decoded bytes to collect
     * @throws \LogicException if the body was already claimed
     * @throws \OverflowException if the payload exceeds the limit
     * @throws \JsonException if decoding fails
     * @throws IoException if reading or decoding the body fails
     * @throws Cancelled if cancellation interrupts the read
     */
    public function readJson(
        bool $associative = true,
        int $depth = 512,
        int $flags = 0,
        int $limit = DEFAULT_BUFFER_LIMIT,
    ): mixed;

    /**
     * Decodes application/x-www-form-urlencoded fields with PHP's query rules.
     *
     * @param non-negative-int $limit maximum decoded bytes to collect
     * @return QueryParams
     * @throws \LogicException if the body was already claimed
     * @throws \OverflowException if the payload exceeds the byte limit or PHP's input limits
     * @throws \RuntimeException if PHP locks display_errors on and cannot report nesting overflow
     * @throws IoException if reading or decoding the body fails
     * @throws Cancelled if cancellation interrupts the read
     */
    public function readUrlEncodedForm(int $limit = DEFAULT_BUFFER_LIMIT): array;

    /**
     * Claims the body immediately. Iteration streams each part and skips its unread bytes before advancing.
     * Malformed input raises InvalidMultipartForm while opening the form, reading a part or advancing.
     * During iteration a read can throw IoException or propagate Cancelled.
     *
     * @param positive-int $maxParts
     * @param positive-int $maxHeaderBytes maximum bytes in each part's header section
     * @return \Traversable<int, MultipartPart>
     * @throws \LogicException if the body was already claimed
     * @throws InvalidMultipartForm if the request has no valid multipart/form-data boundary
     */
    public function readMultipartForm(int $maxParts = 1000, int $maxHeaderBytes = 16 * 1024): \Traversable;

    /**
     * Claims the body immediately. Iteration reads decoded bytes on demand.
     * During iteration a read can throw IoException or propagate Cancelled.
     *
     * @param positive-int $chunkSize maximum decoded bytes per chunk
     * @return \Traversable<int, non-empty-string>
     * @throws \LogicException if the body was already claimed
     */
    public function getIterator(int $chunkSize = 8192): \Traversable;

    /**
     * Reads through the final trailers and discards the bytes.
     *
     * @throws \LogicException if the body was already claimed
     * @throws IoException if reading or decoding the body fails
     * @throws Cancelled if cancellation interrupts the read
     */
    public function drain(): void;

    /**
     * Returns the final fields without claiming or advancing the body.
     *
     * @throws \LogicException if the fields are pending or the reader is no longer available
     */
    public function trailers(): Headers;

    /**
     * Transfers the decoded reader and its trailers to the caller. Close the reader when done.
     * The server also closes it at the end of the exchange, before dispatching RequestEnded.
     *
     * @throws \LogicException if the body was already claimed
     */
    public function takeReader(): BodyReader;
}
