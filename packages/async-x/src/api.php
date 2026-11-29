<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Time\Duration;
use const Thesis\AsyncX\Internal\LOOP;
use const Thesis\AsyncX\Internal\SUPPRESSED;

/**
 * @api
 *
 * @template T
 * @param callable(Group): T $body
 * @return Task<T>
 * @throws Cancelled if the calling task was cancelled
 */
function task(callable $body): Task
{
    return Internal\Task::start($body);
}

/**
 * Starts a daemon owned by the current task.
 *
 * @api
 * @template T
 * @param callable(Group): T $body
 * @return Task<T>
 * @throws Cancelled if the calling task was cancelled
 * @throws \LogicException if called outside a task
 */
function daemon(callable $body): Task
{
    $owner = Internal\Task::current() ?? throw new \LogicException('A daemon needs an owning task.');

    return $owner->daemon($body);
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

    return $task === null ? $body() : $task->shield($body);
}

/**
 * @api
 * @throws Cancelled if the calling task was cancelled
 * @throws \Throwable if an exception is thrown into the waiting fiber
 */
function delay(Duration $duration): void
{
    $suspension = new Internal\Suspension();

    $timer = LOOP->delay($duration, $suspension->resume(...));

    try {
        Internal\suspend($suspension, Internal\Task::current());
    } finally {
        $timer->cancel();
    }
}

/**
 * Yields to the event loop and observes cancellation before and after the wait.
 *
 * @api
 * @throws Cancelled if the calling task was cancelled outside a shield
 */
function checkpoint(): void
{
    if (\Fiber::getCurrent() === null) {
        LOOP->tick();

        return;
    }

    $caller = Internal\Task::current();
    $caller?->checkCancellation();

    $suspension = new Internal\Suspension();
    LOOP->queue($suspension->resume(...));
    Internal\suspend($suspension, $caller);
}

/**
 * Runs $body in a child task and waits for its descendants, including cancellation cleanup.
 *
 * @api
 * @template T
 * @param callable(Group): T $body
 * @return T
 * @throws TimedOut if the deadline cancels the operation
 * @throws Cancelled if the calling task was cancelled
 * @throws \Throwable if the operation fails
 */
function timeout(Duration $limit, callable $body): mixed
{
    return Internal\Task::start($body)->awaitWithin($limit);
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
