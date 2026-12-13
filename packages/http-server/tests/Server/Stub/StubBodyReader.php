<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Stub;

use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Io\ExclusiveReader;
use Thesis\Io\Reader;
use Thesis\Io\StreamClosed;
use const Thesis\Http\EMPTY_HEADERS;

final class StubBodyReader extends ExclusiveReader implements BodyReader
{
    public bool $isBuffered = true;

    public bool $mayHaveTrailers {
        get => !$this->fields->isEmpty;
    }

    public private(set) bool $isClosed = false;

    /**
     * @param ?non-negative-int $size
     */
    public function __construct(
        private readonly Reader $reader,
        public readonly ?int $size,
        private readonly Headers $fields = EMPTY_HEADERS,
    ) {}

    protected function doRead(int $max): ?string
    {
        if ($this->isClosed) {
            throw new StreamClosed('The body is closed.');
        }

        return $this->reader->read($max);
    }

    public function trailers(): Headers
    {
        if ($this->isClosed) {
            throw new \LogicException('The closed reader has released its trailers.');
        }

        return $this->fields;
    }

    public function close(): void
    {
        $this->isClosed = true;
    }
}
