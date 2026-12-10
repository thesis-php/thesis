<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Stub;

use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Io\ExclusiveReader;

final class PrefixedBodyReader extends ExclusiveReader implements BodyReader
{
    public ?int $size {
        get => null;
    }

    public bool $isBuffered {
        get => $this->body->isBuffered;
    }

    public bool $mayHaveTrailers {
        get => $this->body->mayHaveTrailers;
    }

    private bool $hasPrefix = true;

    public function __construct(
        private readonly BodyReader $body,
    ) {}

    protected function doRead(int $max): ?string
    {
        if ($this->hasPrefix) {
            $this->hasPrefix = false;

            return '!';
        }

        return $this->body->read($max);
    }

    public function trailers(): Headers
    {
        return $this->body->trailers();
    }

    public function close(): void
    {
        $this->body->close();
    }
}
