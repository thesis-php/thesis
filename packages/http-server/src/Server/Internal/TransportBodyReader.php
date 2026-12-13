<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Http\Internal\Http1\ChunkedReader;
use Thesis\Http\Internal\Http1\FixedLengthReader;
use Thesis\Http\Internal\Http1\MalformedMessage;
use Thesis\Http\Status;
use Thesis\Io\ExclusiveReader;
use Thesis\Io\IoException;

/**
 * @internal
 */
final class TransportBodyReader extends ExclusiveReader implements BodyReader
{
    public ?int $size {
        get => $this->body->size;
    }

    public bool $isBuffered {
        get => false;
    }

    public bool $mayHaveTrailers {
        get => $this->body->mayHaveTrailers;
    }

    public private(set) ?IoException $failure = null;

    /**
     * @param ?non-negative-int $remaining the remaining decoded-byte budget for a chunked body
     */
    public function __construct(
        private readonly FixedLengthReader|ChunkedReader $body,
        private ?ContinueResponse $continue,
        private ?int $remaining = null,
    ) {}

    private function __clone() {}

    /**
     * @param non-negative-int $limit
     * @return ?non-empty-string
     */
    public function tryReadBufferedBody(int $limit): ?string
    {
        if ($this->continue !== null || $this->failure !== null || !$this->body instanceof ChunkedReader) {
            return null;
        }

        return $this->body->tryReadBufferedBody(min($limit, $this->remaining ?? $limit));
    }

    protected function doRead(int $max): ?string
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        if ($this->continue !== null) {
            $this->continue->send();
            $this->continue = null;
        }

        try {
            if ($this->remaining === null) {
                return $this->body->read($max);
            }

            // At the limit the decoder must still consume the last chunk and its trailers.
            $bytes = $this->body->read(max(1, min($max, $this->remaining)));

            if ($bytes !== null) {
                $remaining = $this->remaining - \strlen($bytes);

                if ($remaining < 0) {
                    throw new MalformedMessage('The request body exceeds its byte limit.', Status::CONTENT_TOO_LARGE);
                }

                $this->remaining = $remaining;
            }

            return $bytes;
        } catch (IoException $failure) {
            $this->failure = $failure;

            throw $failure;
        }
    }

    public function trailers(): Headers
    {
        return $this->body->trailers();
    }

    // The connection owns the transport. Closing either HTTP/1 decoder has no effect.
    public function close(): void {}
}
