<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Thesis\Async\Cancelled;
use Thesis\Http\Body\InMemory;
use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Http\Server\Internal\MultipartReader;
use Thesis\Http\Server\Internal\TransportBodyReader;
use Thesis\Io\IoException;
use function Thesis\exceptionally;
use function Thesis\Http\Internal\collectBody;
use const Thesis\Http\DEFAULT_BUFFER_LIMIT;
use const Thesis\Http\EMPTY_BODY;

/**
 * The decoded payload of one server request. All read methods share a single claim.
 *
 * @api
 * @implements \IteratorAggregate<int, non-empty-string>
 * @phpstan-import-type QueryParams from Request
 */
final class RequestBody implements \IteratorAggregate
{
    private readonly BodyReader $body;

    /**
     * @internal
     */
    public private(set) bool $isClaimed = false;

    private bool $transferred = false;

    private ?Headers $finalTrailers = null;

    /**
     * @internal
     * @param non-empty-string|BodyReader $body
     */
    public function __construct(
        string|BodyReader $body,
        private readonly Headers $headers,
    ) {
        $this->body = \is_string($body) ? new InMemory($body) : $body;
    }

    /**
     * A failed or cancelled read closes the body and keeps it claimed.
     *
     * @param non-negative-int $limit maximum decoded bytes to collect
     * @throws \OverflowException if the payload exceeds the collection limit
     * @throws \LogicException if the body was already claimed
     * @throws IoException if reading or decoding the body fails
     * @throws Cancelled if cancellation interrupts the read
     */
    public function readBytes(int $limit = DEFAULT_BUFFER_LIMIT): string
    {
        $body = $this->claimBody();

        try {
            $bytes = $body instanceof TransportBodyReader ? $body->tryReadBufferedBody($limit) : null;
            $bytes ??= collectBody($body, $limit);
            $this->finalTrailers = $body->trailers();

            return $bytes;
        } finally {
            $body->close();
        }
    }

    /**
     * Reads the body to the end and discards each chunk.
     *
     * @throws IoException if reading the body fails
     * @throws \LogicException if the body was already claimed
     * @throws Cancelled if cancellation interrupts the read
     */
    public function drain(): void
    {
        $body = $this->claimBody();

        if ($body === EMPTY_BODY) {
            // Reading the shared empty body gives EOF and the same empty trailers, and closing it has no effect.
            // @infection-ignore ReturnRemoval
            return;
        }

        try {
            while ($body->read(8192) !== null);

            $this->finalTrailers = $body->trailers();
        } finally {
            $body->close();
        }
    }

    /**
     * Claims the body immediately. Iteration reads decoded bytes on demand.
     * During iteration a read can throw IoException or propagate Cancelled.
     *
     * @param positive-int $chunkSize maximum decoded bytes per chunk
     * @return \Traversable<int, non-empty-string>
     * @throws \LogicException if the body was already claimed
     */
    public function getIterator(int $chunkSize = 8192): \Traversable
    {
        return $this->iterate($this->claimBody(), $chunkSize);
    }

    /**
     * Returns the final fields without claiming or advancing the body.
     *
     * @throws \LogicException if trailer fields are still pending
     */
    public function trailers(): Headers
    {
        return $this->finalTrailers ?? $this->body->trailers();
    }

    /**
     * Takes the body and decodes the whole payload as JSON.
     *
     * @param int<1, 2147483647> $depth
     * @param non-negative-int $limit maximum payload bytes to collect
     * @throws \LogicException if the body has already been taken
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
    ): mixed {
        $bytes = $this->readBytes($limit);

        return json_decode(
            json: $bytes,
            associative: $associative,
            depth: $depth,
            flags: $flags | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * Takes the body and decodes application/x-www-form-urlencoded fields with PHP's query rules.
     *
     * @param non-negative-int $limit maximum payload bytes to collect
     * @return QueryParams
     * @throws \LogicException if the body has already been taken
     * @throws \OverflowException if the payload exceeds the byte limit or PHP's input limits
     * @throws \RuntimeException if PHP locks display_errors on and cannot report nesting overflow
     * @throws IoException if reading or decoding the body fails
     * @throws Cancelled if cancellation interrupts the read
     */
    public function readUrlEncodedForm(int $limit = DEFAULT_BUFFER_LIMIT): array
    {
        $bytes = $this->readBytes($limit);

        // PHP only warns about excessive nesting when display_errors is off.
        $display = null;

        // An if condition performs the same boolean conversion as the cast required by static analysis.
        if (/* @infection-ignore CastBool */ (bool) \ini_get('display_errors')) {
            $display = ini_set('display_errors', '0');

            if ($display === false) {
                throw new \RuntimeException('Cannot disable display_errors to detect PHP form nesting overflow.');
            }
        }

        try {
            return exceptionally(static function () use ($bytes) {
                parse_str($bytes, $fields);

                /** @var QueryParams $fields */
                return $fields;
            }, E_WARNING);
        } catch (\ErrorException $error) {
            throw new \OverflowException($error->getMessage(), previous: $error);
        } finally {
            if ($display !== null) {
                ini_set('display_errors', $display);
            }
        }
    }

    /**
     * Takes the body immediately. Iteration streams each part and skips its unread bytes before advancing.
     * Malformed input raises InvalidMultipartForm while opening the form, reading a part or advancing.
     * During iteration a read can throw IoException or propagate Cancelled.
     *
     * @param positive-int $maxParts
     * @param positive-int $maxHeaderBytes maximum bytes in each part's header section
     * @return \Traversable<int, MultipartPart>
     * @throws \LogicException if the body has already been taken
     * @throws InvalidMultipartForm if the request has no valid multipart/form-data boundary
     */
    public function readMultipartForm(int $maxParts = 1000, int $maxHeaderBytes = 16 * 1024): \Traversable
    {
        return MultipartReader::parts($this->transferBody(), $this->headers->get('content-type'), $maxParts, $maxHeaderBytes);
    }

    /**
     * Transfers the reader to the caller, who must close it.
     *
     * @internal
     * @throws \LogicException if the body was already claimed
     */
    public function transferBody(): BodyReader
    {
        $body = $this->claimBody();
        $this->transferred = true;

        return $body;
    }

    /**
     * @internal
     */
    public function drainIfUnclaimed(): void
    {
        if (!$this->isClaimed && $this->body !== EMPTY_BODY) {
            $this->drain();
        }
    }

    private function claimBody(): BodyReader
    {
        if ($this->isClaimed) {
            throw new \LogicException('The message body has already been taken.');
        }

        $this->isClaimed = true;

        return $this->body;
    }

    /**
     * @param positive-int $chunkSize
     * @return \Traversable<int, non-empty-string>
     */
    private function iterate(BodyReader $body, int $chunkSize): \Traversable
    {
        try {
            while (($bytes = $body->read($chunkSize)) !== null) {
                yield $bytes;
            }

            $this->finalTrailers = $body->trailers();
        } finally {
            $body->close();
        }
    }

    public function __destruct()
    {
        if (!$this->transferred) {
            $this->body->close();
        }
    }

    private function __clone() {}
}
