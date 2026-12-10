<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal\Http1\Stub;

use Thesis\Http\Body\InMemory;
use Thesis\Http\BodyReader;
use Thesis\Http\Headers;

final class StubUnknownLengthBodyReader implements BodyReader
{
    public ?int $size {
        get => null;
    }

    public bool $isBuffered {
        get => true;
    }

    public bool $mayHaveTrailers {
        get => $this->body->mayHaveTrailers;
    }

    private readonly InMemory $body;

    public function __construct(string $bytes)
    {
        $this->body = new InMemory($bytes);
    }

    public function read(int $max): ?string
    {
        return $this->body->read($max);
    }

    public function trailers(): Headers
    {
        return $this->body->trailers();
    }

    public function close(): void {}
}
