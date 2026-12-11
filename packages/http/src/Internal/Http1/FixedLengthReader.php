<?php

declare(strict_types=1);

namespace Thesis\Http\Internal\Http1;

use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Io\Buffer;
use Thesis\Io\ExclusiveReader;
use Thesis\Io\Reader;
use Thesis\Io\ReadFailed;
use Thesis\Io\UnexpectedEof;
use const Thesis\Http\EMPTY_HEADERS;

/**
 * Reads a body of exactly the given size from a connection. The connection owner keeps the buffer
 * and any bytes left in it for the next message. Closing the body leaves the connection open.
 *
 * @internal
 */
final class FixedLengthReader extends ExclusiveReader implements BodyReader
{
    public bool $isBuffered {
        get => false;
    }

    public bool $isFullyBuffered {
        get => $this->buffer->count() >= $this->remaining;
    }

    public bool $mayHaveTrailers {
        get => false;
    }

    /**
     * @var non-negative-int
     */
    public private(set) int $remaining;

    /**
     * @var ?\Closure(): void
     */
    public ?\Closure $onComplete = null;

    /**
     * @param non-negative-int $size the total number of body bytes
     */
    public function __construct(
        private readonly Buffer $buffer,
        private readonly Reader $reader,
        public readonly int $size,
    ) {
        $this->remaining = $size;
    }

    private function __clone() {}

    protected function doRead(int $max): ?string
    {
        if ($this->remaining === 0) {
            return null;
        }

        $length = min($max, $this->remaining);
        $buffered = $this->buffer->count();
        $bytes = $buffered > 0 ? $this->buffer->read(min($length, $buffered)) : $this->reader->read($length);

        if ($bytes === null) {
            $received = $this->size - $this->remaining;

            throw new ReadFailed(
                message: \sprintf('The body has ended after %d of %d bytes.', $received, $this->size),
                previous: new UnexpectedEof(),
            );
        }

        /** @var non-negative-int a reader gives at most the bytes it is asked for */
        $remaining = $this->remaining - \strlen($bytes);

        if ($remaining === 0) {
            $this->complete();
        } else {
            $this->remaining = $remaining;
        }

        return $bytes;
    }

    /**
     * The connection owns the unclaimed body and has all its bytes in the buffer.
     */
    public function skipBuffered(): void
    {
        $this->buffer->skip($this->remaining);
        $this->complete();
    }

    private function complete(): void
    {
        $this->remaining = 0;
        $this->onComplete?->__invoke();
        $this->onComplete = null;
    }

    public function trailers(): Headers
    {
        return EMPTY_HEADERS;
    }

    public function close(): void {}
}
