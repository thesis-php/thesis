<?php

declare(strict_types=1);

namespace Thesis\Async;

use Thesis\Async\Internal\Suspension;
use Time\Duration;
use Time\TimeException;
use const Thesis\Async\Internal\LOOP;
use const Thesis\Async\Internal\SUPPRESSED;

/**
 * Runs the body with its own group and returns its result after the group finishes.
 * A failure cancels the group's remaining work. The caller can catch the error and continue.
 *
 * @api
 * @template T
 * @param callable(Group): T $body
 * @param ?non-empty-string $label
 * @return T
 * @throws \Throwable if the body or a child fails, or a loop callback throws at top level
 * @throws Deadlock if the loop runs out of work before the top-level call finishes
 * @throws Cancelled if the calling task was cancelled
 * @throws TaskCancelled if the group cancels this call
 */
function async(callable $body, ?string $label = null): mixed
{
    return Internal\Task::call($body(...), $label)->outcome();
}

/**
 * Waits for the group as async() does. Returns the body's value or a failure from the body or a child.
 *
 * @api
 * @template T
 * @param callable(Group): T $body
 * @param ?non-empty-string $label
 * @return Settled<T>
 * @throws Cancelled if the calling task was cancelled
 * @throws TaskCancelled if the group cancels this call
 * @throws Deadlock if the loop runs out of work before the top-level call finishes
 * @throws \Throwable if a loop callback throws while the top-level caller waits
 */
function asyncSettled(callable $body, ?string $label = null): Settled
{
    return Internal\Task::call($body(...), $label)->settled();
}

/**
 * Defers cancellation of the current task at waits inside $body.
 * Failures from $body reach the caller unchanged, except that expiry of this shield becomes TimedOut.
 * With a timeout the body has its own deadline and runs on the caller's fiber.
 * From {main} a timed call starts a worker, as timeout() does.
 *
 * @api
 * @template T
 * @param callable(): T $body
 * @return T
 * @throws TimedOut if the local deadline cancels the body
 * @throws TimeException if the deadline exceeds the range of the loop clock before the body starts
 * @throws Deadlock if nothing can finish cleanup after the deadline at top level
 * @throws \Throwable if a loop callback throws while a timed shield drives the loop at top level
 */
function shield(callable $body, ?Duration $timeout = null): mixed
{
    $task = Internal\Task::current();

    if ($timeout !== null) {
        $call = new Internal\Task(
            body: static fn() => $body(),
            parent: $task,
            kind: $task === null ? Internal\TaskKind::Call : Internal\TaskKind::ShieldedCall,
            limit: $timeout,
        );
        // Release temporary callables inside the protected body, including destructors that wait.
        unset($body);

        return $call->awaitShield($task, $timeout);
    }

    if ($task === null) {
        return $body();
    }

    return $task->shield($body);
}

/**
 * Checks cancellation without yielding to the event loop.
 *
 * @api
 * @throws Cancelled if the calling task was cancelled outside a shield
 */
function throwIfCancelled(): void
{
    Internal\Task::current()?->throwIfCancelledUnlessShielded();
}

/**
 * Runs the callback once between tasks in the next batch of ready work.
 * The callback can outlive the calling task and its group.
 *
 * @api
 * @param callable(): void $callback must not suspend
 * @param-later-invoked-callable $callback
 * @return \Closure(): void cancels the callback if it has not started
 */
function queue(callable $callback): \Closure
{
    return Internal\PendingCallback::queue($callback(...))->cancel(...);
}

/**
 * Yields to the event loop and observes cancellation before and after the wait.
 *
 * @api
 * @throws Cancelled if the calling task was cancelled outside a shield
 * @throws \Throwable if a loop callback throws during the tick at top level
 */
function checkpoint(): void
{
    if (\Fiber::getCurrent() === null) {
        LOOP->tick();

        return;
    }

    $task = Internal\Task::current();
    $task?->throwIfCancelledUnlessShielded();

    // Already queued. Cancellation only has to be checked when we resume.
    $suspension = new Suspension();
    LOOP->queue($suspension);
    $suspension->suspend();

    $task?->throwIfCancelledUnlessShielded();
}

/**
 * Runs $body in a child task and waits for its descendants, including cancellation cleanup.
 *
 * @api
 * @template T
 * @param callable(Group): T $body
 * @param ?non-empty-string $label
 * @return T
 * @throws TimedOut if the deadline cancels the task
 * @throws Cancelled if the calling task was cancelled
 * @throws TaskCancelled if the group cancels this call
 * @throws \Throwable if the body or a child fails
 * @throws TimeException if the deadline exceeds the range of the loop clock
 */
function timeout(Duration $limit, callable $body, ?string $label = null): mixed
{
    return Internal\Task::timeout(
        limit: $limit,
        body: $body(...),
        onExpiry: static fn(Cancelled $cause) => throw new TimedOut($limit, $cause),
        label: $label,
    );
}

/**
 * Returns the time left until the current task's nearest deadline, or zero after expiry.
 * Returns null outside a deadline or inside a shield without a timeout.
 *
 * @api
 */
function remaining(): ?Duration
{
    return Internal\Task::current()?->remaining();
}

/**
 * Like timeout(), but returns $default when its own deadline expires.
 *
 * @api
 * @template T
 * @template D
 * @param callable(Group): T $body
 * @param D $default
 * @param ?non-empty-string $label
 * @return T|D
 * @throws Cancelled if the calling task was cancelled
 * @throws TaskCancelled if the group cancels this call
 * @throws \Throwable if the body or a child fails
 * @throws TimeException if the deadline exceeds the range of the loop clock
 */
function timeoutOr(Duration $limit, callable $body, mixed $default = null, ?string $label = null): mixed
{
    return Internal\Task::timeout(
        limit: $limit,
        body: $body(...),
        onExpiry: static fn() => $default,
        label: $label,
    );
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
