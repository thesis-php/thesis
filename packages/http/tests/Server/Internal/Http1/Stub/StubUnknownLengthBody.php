<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal\Http1\Stub;

use Thesis\Http\Body;
use Thesis\Http\Body\StringBody;
use Thesis\Http\Headers;

final class StubUnknownLengthBody implements Body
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

    private readonly StringBody $body;

    public function __construct(string $bytes)
    {
        $this->body = new StringBody($bytes);
    }

    public function read(int $max): ?string
    {
        return $this->body->read($max);
    }

    public function discard(): Headers
    {
        return $this->body->discard();
    }

    public function readAll(int $limit = self::DEFAULT_BUFFER_LIMIT): string
    {
        return $this->body->readAll($limit);
    }

    public function trailers(): Headers
    {
        return $this->body->trailers();
    }

    public function close(): void {}
}
