<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Thesis\Http\Body;
use Thesis\Http\Body\StreamingBody;
use Thesis\Http\ContentCoding\DecodingFailed;
use Thesis\Http\Headers;
use Thesis\Http\Status;
use Thesis\Io\StreamClosed;

/**
 * @internal
 */
final class LimitedBody extends StreamingBody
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

    private bool $closed = false;

    /**
     * @param non-negative-int $remaining
     */
    public function __construct(
        private readonly Body $source,
        private int $remaining,
    ) {}

    private function __clone() {}

    protected function readPayload(int $max): ?string
    {
        if ($this->closed) {
            throw new StreamClosed('The limited request body is closed.');
        }

        // At the limit, read one byte to distinguish EOF (including trailers) from an oversized body.
        $bytes = $this->source->read($this->remaining === 0 ? 1 : min($this->remaining, $max));

        if ($this->closed) { // @phpstan-ignore if.alwaysFalse (close() can run while the source read waits)
            throw new StreamClosed('The limited request body is closed.');
        }

        if ($bytes !== null) {
            $remaining = $this->remaining - \strlen($bytes);

            if ($remaining < 0) {
                $this->close();

                throw new DecodingFailed('The request body exceeds its byte limit.', Status::CONTENT_TOO_LARGE);
            }

            $this->remaining = $remaining;
        }

        return $bytes;
    }

    public function trailers(): Headers
    {
        return $this->source->trailers();
    }

    public function close(): void
    {
        $this->closed = true;
        $this->source->close();
    }
}
