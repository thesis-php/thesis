<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Http\Server\Internal\MultipartReader;
use Thesis\Io\ExclusiveReader;
use const Thesis\Http\EMPTY_HEADERS;

/**
 * A form field or uploaded file, readable until the iterator advances.
 *
 * @api
 */
final class MultipartPart extends ExclusiveReader implements BodyReader
{
    private bool $finished = false;

    public ?int $size {
        get => null;
    }

    public bool $isBuffered {
        get => false;
    }

    public bool $mayHaveTrailers {
        get => false;
    }

    public readonly string $name;

    public readonly ?string $filename;

    public readonly ?string $contentType;

    /**
     * @internal
     */
    public function __construct(
        string $name,
        ?string $filename,
        ?string $contentType,
        private readonly MultipartReader $reader,
    ) {
        $this->name = $name;
        $this->filename = $filename;
        $this->contentType = $contentType;
    }

    protected function doRead(int $max): ?string
    {
        if ($this->finished) {
            return null;
        }

        $bytes = $this->reader->readPart($max);
        $this->finished = $bytes === null;

        return $bytes;
    }

    public function trailers(): Headers
    {
        return EMPTY_HEADERS;
    }

    public function close(): void
    {
        if (!$this->finished) {
            $this->reader->close();
        }
    }

    private function __clone() {}
}
