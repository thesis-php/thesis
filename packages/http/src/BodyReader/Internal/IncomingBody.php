<?php

declare(strict_types=1);

namespace Thesis\Http\BodyReader\Internal;

use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use function Thesis\Http\Internal\collectBody;
use const Thesis\Http\DEFAULT_BUFFER_LIMIT;

/**
 * One consumer per incoming message, even when the underlying reader is shared or empty.
 *
 * @internal
 * @implements \IteratorAggregate<int, non-empty-string>
 */
abstract class IncomingBody implements \IteratorAggregate
{
    final public bool $isClaimed {
        get => $this->reader === null;
    }

    private ?BodyReader $reader;

    private ?Headers $finalTrailers = null;

    public function __construct(BodyReader $reader)
    {
        $this->reader = $reader;
    }

    final protected function __clone() {}

    final public function takeReader(): BodyReader
    {
        $reader = $this->reader ?? throw new \LogicException('The message body has already been taken.');
        $this->reader = null;

        return $reader;
    }

    /**
     * @param non-negative-int $limit
     */
    final public function readBytes(int $limit = DEFAULT_BUFFER_LIMIT): string
    {
        $reader = $this->takeReader();

        try {
            $bytes = collectBody($reader, $limit);
            $this->saveTrailers($reader);

            return $bytes;
        } finally {
            $reader->close();
        }
    }

    /**
     * @param int<1, 2147483647> $depth
     * @param non-negative-int $limit
     */
    final public function readJson(
        bool $associative = true,
        int $depth = 512,
        int $flags = 0,
        int $limit = DEFAULT_BUFFER_LIMIT,
    ): mixed {
        return json_decode($this->readBytes($limit), $associative, $depth, $flags | JSON_THROW_ON_ERROR);
    }

    /**
     * @param positive-int $chunkSize
     * @return \Traversable<int, non-empty-string>
     */
    final public function getIterator(int $chunkSize = 8192): \Traversable
    {
        // Claim now. A generator discarded before its first read never enters its finally block.
        return $this->iterate(new PendingBody($this->takeReader()), $chunkSize);
    }

    /**
     * @param positive-int $chunkSize
     * @return \Generator<int, non-empty-string>
     */
    private function iterate(PendingBody $pending, int $chunkSize): \Generator
    {
        $reader = $pending->take();

        try {
            while (($bytes = $reader->read($chunkSize)) !== null) {
                yield $bytes;
            }

            $this->saveTrailers($reader);
        } finally {
            $reader->close();
        }
    }

    final public function drain(): void
    {
        $reader = $this->takeReader();

        try {
            while ($reader->read(8192) !== null);

            $this->saveTrailers($reader);
        } finally {
            $reader->close();
        }
    }

    final public function saveTrailers(BodyReader $reader): void
    {
        // A reader may discard its final fields when closed.
        $this->finalTrailers = $reader->trailers();
    }

    final public function trailers(): Headers
    {
        if ($this->reader !== null) {
            return $this->reader->trailers();
        }

        return $this->finalTrailers ?? throw new \LogicException('Trailer fields are unavailable on this message.');
    }

    final public function close(): void
    {
        $reader = $this->reader;
        $this->reader = null;
        $reader?->close();
    }

    final public function __destruct()
    {
        $this->close();
    }
}
