<?php

declare(strict_types=1);

namespace Thesis\Async\Tests;

use Testo\Assert;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;

/**
 * For tests that have to inspect side effects after an expected exception.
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

/**
 * @return array{resource, resource}
 */
function socketPair(): array
{
    $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);
    \assert(\is_array($pair) && isset($pair[0], $pair[1]));

    return [$pair[0], $pair[1]];
}

/**
 * From {main}, poll ready streams and signals, then run the callbacks and fibers the poll queued.
 */
function pollAndResume(): void
{
    \Thesis\Async\checkpoint();
    \Thesis\Async\checkpoint();
}

/**
 * @param callable(Group): mixed $body
 */
function assertGroupCancelled(callable $body): void
{
    Assert::instanceOf(thrown(static fn() => \Thesis\Async\async($body)), TaskCancelled::class);
}
