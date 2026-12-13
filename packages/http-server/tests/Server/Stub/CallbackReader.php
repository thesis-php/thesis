<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Stub;

use Thesis\Io\Reader;

final readonly class CallbackReader implements Reader
{
    /**
     * @param \Closure(positive-int): ?non-empty-string $read
     */
    public function __construct(
        private \Closure $read,
    ) {}

    public function read(int $max): ?string
    {
        return ($this->read)($max);
    }
}
