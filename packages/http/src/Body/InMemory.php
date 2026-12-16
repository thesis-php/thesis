<?php

declare(strict_types=1);

namespace Thesis\Http\Body;

use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use const Thesis\Http\EMPTY_HEADERS;

/**
 * @api
 * @phpstan-import-type HeadersInput from Headers
 */
final class InMemory implements BodyReader
{
    public int $size {
        get => \strlen($this->bytes);
    }

    public bool $isBuffered {
        get => true;
    }

    public bool $mayHaveTrailers {
        get => !$this->trailers->isEmpty;
    }

    private int $offset = 0;

    private readonly Headers $trailers;

    /**
     * @param HeadersInput $trailers
     * @throws \ValueError if a trailer name or value is invalid
     */
    public function __construct(
        private readonly string $bytes,
        array|Headers $trailers = EMPTY_HEADERS,
    ) {
        $this->trailers = Headers::normalize($trailers);
    }

    private function __clone() {}

    public function trailers(): Headers
    {
        return $this->trailers;
    }

    public function read(int $max): ?string
    {
        $bytes = substr($this->bytes, $this->offset, $max);

        if ($bytes === '') {
            return null;
        }

        $this->offset += \strlen($bytes);

        return $bytes;
    }

    public function close(): void {}
}
