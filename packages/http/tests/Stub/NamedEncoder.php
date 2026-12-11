<?php

declare(strict_types=1);

namespace Thesis\Http\Stub;

use Thesis\Http\BodyReader;
use Thesis\Http\ContentEncoder;

final readonly class NamedEncoder implements ContentEncoder
{
    /**
     * @param non-empty-list<non-empty-lowercase-string> $names
     */
    public function __construct(
        public array $names,
    ) {}

    public function encode(BodyReader $body): BodyReader
    {
        return $body;
    }
}
