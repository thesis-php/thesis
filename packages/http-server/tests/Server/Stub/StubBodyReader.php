<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Stub;

use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Io\ExclusiveReader;
use Thesis\Io\Reader;
use const Thesis\Http\EMPTY_HEADERS;

final class StubBodyReader extends ExclusiveReader implements BodyReader
{
    public bool $isBuffered = true;

    public bool $mayHaveTrailers {
        get => false;
    }

    /**
     * @param ?non-negative-int $size
     */
    public function __construct(
        private readonly Reader $reader,
        public readonly ?int $size,
    ) {}

    protected function doRead(int $max): ?string
    {
        return $this->reader->read($max);
    }

    public function trailers(): Headers
    {
        return EMPTY_HEADERS;
    }

    public function close(): void {}
}
