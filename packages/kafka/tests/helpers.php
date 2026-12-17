<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;

/**
 * What $fn throws, for a test that goes on after the failure or awaits it from a task: a task that throws
 * fails its group.
 * When the exception is the only outcome, use Expect::exception() instead.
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
