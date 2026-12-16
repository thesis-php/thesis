<?php

declare(strict_types=1);

namespace Thesis\Process;

/**
 * @api
 */
final readonly class Exited
{
    public function __construct(
        public int $code,
    ) {}
}
