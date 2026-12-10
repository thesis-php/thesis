<?php

declare(strict_types=1);

namespace Thesis\Http\ContentCoding\Internal;

use Thesis\Http\Body\InMemory;
use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Io\ExclusiveReader;
use Thesis\Io\ReadFailed;
use Thesis\Io\StreamClosed;

/**
 * @internal
 */
final class DeflatingBodyReader extends ExclusiveReader implements BodyReader
{
    private const int READ_SIZE = 8192;

    public ?int $size {
        get => null;
    }

    public bool $isBuffered {
        get => $this->body->isBuffered;
    }

    public bool $mayHaveTrailers {
        get => $this->body->mayHaveTrailers;
    }

    private ?\DeflateContext $context = null;

    private bool $finished = false;

    private string $output = '';

    private int $offset = 0;

    private bool $closed = false;

    /**
     * @param ZLIB_ENCODING_GZIP|ZLIB_ENCODING_DEFLATE $encoding
     */
    public function __construct(
        private readonly BodyReader $body,
        private readonly int $encoding,
    ) {}

    private function __clone() {}

    protected function doRead(int $max): ?string
    {
        while ($this->offset === \strlen($this->output)) {
            if ($this->closed) {
                throw new StreamClosed('The compressed response body is closed.');
            }

            if ($this->finished) {
                return null;
            }

            $bytes = $this->body->read(self::READ_SIZE);

            if ($this->closed) { // @phpstan-ignore if.alwaysFalse (close() can run while the source read waits)
                throw new StreamClosed('The compressed response body is closed.');
            }

            if ($this->context === null) {
                $context = deflate_init($this->encoding);
                \assert($context !== false);
                $this->context = $context;
            }

            $this->finished = $bytes === null
                || ($this->body instanceof InMemory && \strlen($bytes) < self::READ_SIZE);
            $output = deflate_add($this->context, $bytes ?? '', $this->finished ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);

            if ($output === false) {
                $this->close();

                throw new ReadFailed('Failed to compress the response body.');
            }

            if ($this->finished) {
                $this->context = null;
            }

            $this->output = $output;
            $this->offset = 0;
        }

        $bytes = substr($this->output, $this->offset, $max);
        $this->offset += \strlen($bytes);

        \assert($bytes !== '');

        return $bytes;
    }

    public function trailers(): Headers
    {
        return HeadersForCoding::encoded($this->body->trailers());
    }

    public function close(): void
    {
        $this->closed = true;
        $this->output = '';
        $this->offset = 0;
        $this->context = null;
        $this->body->close();
    }
}
