<?php

declare(strict_types=1);

namespace Thesis\Http\Server\RequestIdGenerator;

use Thesis\Http\Headers;
use Thesis\Http\Server\RequestIdGenerator;

/**
 * Returns decimal IDs starting at the configured integer.
 *
 * @api
 */
final class Sequential implements RequestIdGenerator
{
    /**
     * @var int<-1, max>
     */
    private int $sequence;

    /**
     * @param non-negative-int $first
     */
    public function __construct(int $first = 1)
    {
        $this->sequence = $first - 1;
    }

    private function __clone() {}

    /**
     * @return numeric-string
     */
    public function next(Headers $headers): string
    {
        return (string) ++$this->sequence;
    }
}
