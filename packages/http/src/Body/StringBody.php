<?php

declare(strict_types=1);

namespace Thesis\Http\Body;

use Thesis\Http\Headers;
use const Thesis\Http\EMPTY_BODY;
use const Thesis\Http\EMPTY_HEADERS;

/**
 * @api
 * @phpstan-import-type HeadersInput from Headers
 */
final class StringBody implements ReplayableBody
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

    public function fresh(): self
    {
        if ($this->bytes === '' && $this->trailers->isEmpty) {
            return EMPTY_BODY;
        }

        return clone($this, ['offset' => 0]);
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

    public function discard(): Headers
    {
        $this->offset = $this->size;

        return $this->trailers;
    }

    public function readAll(int $limit = self::DEFAULT_BUFFER_LIMIT): string
    {
        if ($this->offset !== 0) {
            throw new \LogicException('The body has already been read.');
        }

        if ($this->size > $limit) {
            throw new \OverflowException("The body exceeds {$limit} bytes.");
        }

        $this->offset = \strlen($this->bytes);

        return $this->bytes;
    }

    public function close(): void {}
}
