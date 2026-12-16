<?php

declare(strict_types=1);

namespace Thesis\Http\Client;

use Thesis\Async\Cancelled;
use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Io\Closer;
use Thesis\Io\IoException;
use const Thesis\Http\DEFAULT_BUFFER_LIMIT;

/**
 * The decoded payload shared by all copies of a client response. Only one consumer can claim it.
 * A failed or cancelled read closes the reader and keeps the body claimed.
 *
 * @api
 * @phpstan-sealed Internal\ResponseBody
 * @extends \IteratorAggregate<int, non-empty-string>
 */
interface ResponseBody extends \IteratorAggregate, Closer
{
    /**
     * True as soon as a read, drain(), getIterator(), takeReader() or close() claims the body,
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
     * Transfers the decoded reader and its trailers to the caller, who must close the reader.
     *
     * @throws \LogicException if the body was already claimed
     */
    public function takeReader(): BodyReader;

    /**
     * Abandons an unclaimed download without waiting. An active reader or iterator stays open.
     */
    public function close(): void;
}
