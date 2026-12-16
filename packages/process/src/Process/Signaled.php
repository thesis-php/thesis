<?php

declare(strict_types=1);

namespace Thesis\Process;

/**
 * @api
 */
final readonly class Signaled
{
    public function __construct(
        public int $signal,
    ) {}
}
