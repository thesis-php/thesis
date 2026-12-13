<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Stub;

use Thesis\Http\BodyReader;
use Thesis\Http\ContentDecoder;

final readonly class CallbackDecoder implements ContentDecoder
{
    /**
     * @param non-empty-list<non-empty-lowercase-string> $names
     * @param \Closure(BodyReader, non-negative-int): BodyReader $decode
     */
    public function __construct(
        public array $names,
        private \Closure $decode,
    ) {}

    public function decode(BodyReader $body, int $maxDecodedBytes): BodyReader
    {
        return ($this->decode)($body, $maxDecodedBytes);
    }
}
