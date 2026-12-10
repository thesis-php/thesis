<?php

declare(strict_types=1);

namespace Thesis\Http\ContentCoding\Internal;

use Thesis\Http\BodyReader;
use Thesis\Http\ContentCoding\DecodingFailed;
use Thesis\Http\Headers;
use Thesis\Http\Status;
use Thesis\Io\ExclusiveReader;
use Thesis\Io\StreamClosed;
use function Thesis\exceptionally;

/**
 * @internal
 */
final class InflatingBodyReader extends ExclusiveReader implements BodyReader
{
    public ?int $size {
        get => null;
    }

    public bool $isBuffered {
        get => $this->source->isBuffered;
    }

    public bool $mayHaveTrailers {
        get => $this->source->mayHaveTrailers;
    }

    private ?\InflateContext $context = null;

    private bool $memberEnded = false;

    private bool $finished = false;

    private bool $closed = false;

    private string $input = '';

    private string $output = '';

    private int $offset = 0;

    /**
     * @param non-negative-int $remaining
     * @param ZLIB_ENCODING_GZIP|ZLIB_ENCODING_DEFLATE $encoding
     */
    public function __construct(
        private readonly BodyReader $source,
        private int $remaining,
        private readonly int $encoding,
    ) {}

    private function __clone() {}

    protected function doRead(int $max): ?string
    {
        try {
            while ($this->offset === \strlen($this->output)) {
                if ($this->closed) {
                    throw new StreamClosed('The decoded request body is closed.');
                }

                if ($this->finished) {
                    return null;
                }

                if ($this->input === '') {
                    // Bound the output of a single inflate call even for highly compressible uploads.
                    $bytes = $this->source->read(1024);

                    if ($this->closed) { // @phpstan-ignore if.alwaysFalse (close() can run while the read waits)
                        throw new StreamClosed('The decoded request body is closed.');
                    }

                    if ($bytes === null) {
                        if (!$this->memberEnded) {
                            throw new DecodingFailed('Incomplete compressed request body.');
                        }

                        $this->finished = true;

                        return null;
                    }

                    $this->input = $bytes;
                }

                if ($this->memberEnded && $this->encoding === ZLIB_ENCODING_DEFLATE) {
                    throw new DecodingFailed('Unexpected bytes after the deflate stream.');
                }

                $this->inflate();
            }

            $bytes = substr($this->output, $this->offset, $max);
            $this->offset += \strlen($bytes);

            \assert($bytes !== '');

            return $bytes;
        } catch (\Throwable $error) {
            $this->close();

            throw $error;
        }
    }

    private function inflate(): void
    {
        $context = $this->context ??= exceptionally(fn() => inflate_init($this->encoding));
        $before = inflate_get_read_len($context);

        try {
            $output = exceptionally(fn() => inflate_add($context, $this->input));
        } catch (\ErrorException $error) {
            throw new DecodingFailed('Invalid compressed request body.', previous: $error);
        }

        $remaining = $this->remaining - \strlen($output);

        if ($remaining < 0) {
            throw new DecodingFailed('The decoded request body exceeds its byte limit.', Status::CONTENT_TOO_LARGE);
        }

        $this->remaining = $remaining;
        $this->output = $output;
        $this->offset = 0;
        $this->memberEnded = inflate_get_status($context) === ZLIB_STREAM_END;

        if ($this->memberEnded) {
            $this->input = substr($this->input, inflate_get_read_len($context) - $before);
            $this->context = null;
        } else {
            $this->input = '';
        }
    }

    public function trailers(): Headers
    {
        if ($this->mayHaveTrailers && !$this->finished) {
            throw new \LogicException('Decoded request trailers are pending.');
        }

        return $this->source->trailers()->without('content-digest', 'repr-digest');
    }

    public function close(): void
    {
        $this->closed = true;
        $this->context = null;
        $this->input = '';
        $this->output = '';
        $this->offset = 0;
        $this->source->close();
    }
}
