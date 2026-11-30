<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Thesis\AsyncX\Internal\Loop;
use Thesis\AsyncX\Internal\Suspension;
use Time\Duration;
use Time\TimeException;
use const Thesis\AsyncX\Internal\SUPPRESSED;
use const Thesis\Time\ZERO;

/**
 * Runs the body with its own group and returns its result after the group finishes.
 *
 * @api
 * @template T
 * @param callable(Group): T $body
 * @return T
 * @throws \Throwable if the body or an unhandled child task fails
 */
function async(callable $body): mixed
{
    return Internal\Task::async($body(...));
}

/**
 * Defers cancellation of the current task at waits inside $body.
 *
 * @api
 * @template T
 * @param callable(): T $body
 * @return T
 * @throws \Throwable if $body throws
 */
function shield(callable $body): mixed
{
    $task = Internal\Task::current();

    if ($task === null) {
        return $body();
    }

    return $task->shield($body(...));
}

/**
 * @api
 * @throws Cancelled if the calling task was cancelled
 * @throws \Throwable if an exception is thrown into the waiting fiber
 */
function delay(Duration $duration): void
{
    $suspension = Suspension::cancellable();
    $cancelTimer = Loop::get()->watchTimer($duration, $suspension);

    try {
        $suspension->suspend();
    } finally {
        $cancelTimer();
    }
}

/**
 * Yields to the event loop and observes cancellation before and after the wait.
 *
 * @api
 * @throws Cancelled if the calling task was cancelled outside a shield
 * @throws \Throwable if an exception is thrown into the yielding fiber
 */
function checkpoint(): void
{
    if (\Fiber::getCurrent() === null) {
        Loop::get()->tick();

        return;
    }

    $suspension = Suspension::cancellable();
    Loop::get()->queue($suspension);
    $suspension->suspend();
}

/**
 * Runs $body in a child task and waits for its descendants, including cancellation cleanup.
 *
 * @api
 * @template T
 * @param callable(Group): T $body
 * @return T
 * @throws TimedOut if the deadline cancels the task
 * @throws Cancelled if the calling task was cancelled
 * @throws \Throwable if the body fails, a child failure goes unhandled, or the waiting fiber is interrupted
 */
function timeout(Duration $limit, callable $body): mixed
{
    return Internal\Task::timeout($limit, $body(...));
}

/**
 * Other unhandled failures attached directly to this error, in completion order.
 *
 * @api
 * @return list<\Throwable>
 */
function suppressed(\Throwable $error): array
{
    return array_values(SUPPRESSED[$error] ?? []);
}

/**
 * Runs the body on its own virtual clock starting at $start.
 * A seed shuffles all work ready at the start of each batch.
 *
 * @api
 * @template T
 * @param callable(): T $body
 * @return T
 * @throws \Throwable if the body fails
 */
function virtualTime(callable $body, ?int $seed = null, Duration $start = ZERO): mixed
{
    return Loop::virtualTime($body(...), $seed, $start);
}

/**
 * Returns monotonic time on the current loop.
 *
 * @api
 */
function now(): Duration
{
    return Loop::get()->now();
}

/**
 * Consumes time without yielding. Advances virtual time or spins on the system monotonic clock.
 *
 * @api
 * @throws \ValueError if the duration is negative
 * @throws TimeException if the end time is outside the range of Time\Duration
 */
function burnCpu(Duration $duration): void
{
    Loop::get()->burnCpu($duration);
}
