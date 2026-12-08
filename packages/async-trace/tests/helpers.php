<?php

declare(strict_types=1);

namespace Thesis\Async\Trace\Tests;

use Testo\Assert;

/**
 * What $fn throws, for a program whose failure must not end the observation around it.
 *
 * @param callable(): mixed $fn
 */
function thrown(callable $fn): \Throwable
{
    try {
        $fn();
    } catch (\Throwable $exception) {
        return $exception;
    }

    Assert::fail('Nothing was thrown.');
}
