<?php

declare(strict_types=1);

namespace Thesis\Http\Server\RequestIdGenerator;

use Random\RandomException;
use Thesis\Http\Headers;
use Thesis\Http\Server\RequestIdGenerator;

/**
 * Prepends one random prefix to the IDs returned by the wrapped generator.
 *
 * @api
 */
final class WithRandomPrefix implements RequestIdGenerator
{
    private ?string $prefix = null;

    /**
     * @param positive-int $bytes number of random bytes encoded as hexadecimal digits
     */
    public function __construct(
        private readonly RequestIdGenerator $generator,
        private readonly int $bytes = 16,
        private readonly string $separator = '-',
    ) {}

    private function __clone() {}

    /**
     * @throws RandomException if the random prefix cannot be generated
     * @throws \Throwable if the wrapped generator throws
     */
    public function next(Headers $headers): string
    {
        return ($this->prefix ??= bin2hex(random_bytes($this->bytes)) . $this->separator)
            . $this->generator->next($headers);
    }
}
