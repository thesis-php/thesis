<?php

declare(strict_types=1);

namespace Thesis\Http\Server\RequestIdGenerator;

use Thesis\Http\Headers;
use Thesis\Http\Server\RequestIdGenerator;

/**
 * Allocates sequential IDs under a prefix for this generator instance.
 *
 * @api
 */
final class Sequential implements RequestIdGenerator
{
    /**
     * @param positive-int $prefixBytes number of random bytes in the hexadecimal prefix
     */
    public static function withRandomPrefix(int $prefixBytes = 8): self
    {
        return new self(bin2hex(random_bytes($prefixBytes)));
    }

    /**
     * @var non-negative-int
     */
    private int $sequence = 0;

    public function __construct(
        private readonly string $prefix = '',
    ) {}

    private function __clone() {}

    public function next(Headers $headers): string
    {
        return $this->prefix . ++$this->sequence;
    }
}
