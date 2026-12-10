<?php

declare(strict_types=1);

namespace Thesis\Http\Body\Internal;

use Thesis\Async\Pacer;
use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Io\ExclusiveReader;
use Thesis\Io\StreamClosed;
use const Thesis\Http\EMPTY_HEADERS;

/**
 * @internal
 */
abstract class FileReader extends ExclusiveReader implements BodyReader
{
    public bool $isBuffered {
        get => false;
    }

    public bool $mayHaveTrailers {
        get => false;
    }

    private readonly Pacer $pacer;

    private int $remaining;

    /**
     * @param non-negative-int $size
     */
    public function __construct(
        private ?OpenedFile $file,
        private int $offset,
        public readonly int $size,
    ) {
        $this->pacer = new Pacer(perTick: 16);
        $this->remaining = $size;
    }

    final protected function __clone() {}

    protected function doRead(int $max): ?string
    {
        $this->pacer->pace();

        if ($this->file === null) {
            throw new StreamClosed('The file body is closed.');
        }

        if ($this->remaining <= 0) {
            return null;
        }

        $bytes = $this->file->readAt($this->offset, min($max, $this->remaining, 1024 * 1024));
        $this->offset += \strlen($bytes);
        $this->remaining -= \strlen($bytes);

        return $bytes;
    }

    final public function trailers(): Headers
    {
        return EMPTY_HEADERS;
    }

    final public function close(): void
    {
        $this->file = null;
    }
}
