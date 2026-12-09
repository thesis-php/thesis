<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Thesis\Http\Body\StreamingBody;
use Thesis\Http\Headers;
use Thesis\Http\Server\Internal\MultipartReader;
use const Thesis\Http\EMPTY_HEADERS;

/**
 * A form field or uploaded file, readable until the iterator advances.
 *
 * @api
 */
final class MultipartPart extends StreamingBody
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

    /**
     * @internal
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $filename,
        public readonly ?string $contentType,
        private readonly MultipartReader $reader,
    ) {}

    protected function readPayload(int $max): ?string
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
