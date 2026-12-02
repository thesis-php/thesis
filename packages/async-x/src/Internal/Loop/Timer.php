<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Time\Duration;

/**
 * @internal
 */
final readonly class Timer
{
    public function __construct(
        public string $id,
        public Duration $deadline,
    ) {}
}
