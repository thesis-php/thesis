<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Thesis\AsyncX\Internal\Suspension;
use Time\Duration;
use Time\TimeException;
use function Thesis\AsyncX\Internal\scope;
use const Thesis\AsyncX\Internal\LOOP;
use const Thesis\AsyncX\Internal\SUPPRESSED;

/**
 * Runs a non-suspending callback between tasks in the next batch of ready work.
 *
 * @api
 * @param callable(): void $callback
 */
function defer(callable $callback): void
{
    LOOP->queue($callback(...));
}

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
 * Runs the tasks concurrently and returns their results in input order.
 * The first failure cancels the remaining tasks and waits for their cleanup.
 *
 * @api
 * @template K of array-key
 * @template T
 * @param array<K, callable(): T> $tasks
 * @return array<K, T>
 */
function all(array $tasks): array
{
    $handles = async(static function (Group $group) use ($tasks) {
        $handles = [];

        foreach ($tasks as $key => $task) {
            $handles[$key] = $group->task(static function () use ($task, &$handles) {
                try {
                    return $task();
                } catch (\Throwable $error) {
                    foreach ($handles as $handle) {
                        $handle->cancel();
                    }

                    $handles = [];

                    throw $error;
                }
            });
        }

        return $handles;
    });

    return array_map(static fn(Task $handle) => $handle->await(), $handles);
}

/**
 * Returns the successes and failures separately, each in input order.
 *
 * @api
 * @template K of array-key
 * @template T
 * @param array<K, callable(): T> $tasks
 * @return array{array<K, T>, array<K, \Throwable>}
 */
function allSettled(array $tasks): array
{
    return async(static function (Group $group) use ($tasks) {
        $handles = [];

        foreach ($tasks as $key => $task) {
            $handles[$key] = $group->task(static fn() => $task());
        }

        $results = [];
        $errors = [];

        foreach ($handles as $key => $handle) {
            try {
                $results[$key] = $handle->await();
            } catch (\Throwable $error) {
                if (Internal\Task::current()?->isCancellation($error) === true) {
                    throw $error;
                }

                $errors[$key] = $error;
            }
        }

        return [$results, $errors];
    });
}

/**
 * Returns the first success after cancelling and joining the remaining tasks.
 * If every task fails, throws the first failure with the rest available through suppressed().
 *
 * @api
 * @template T
 * @param array<callable(): T> $tasks
 * @return T
 * @throws \ValueError if the input is empty
 */
function race(array $tasks): mixed
{
    if ($tasks === []) {
        throw new \ValueError('race() needs at least 1 task, got 0.');
    }

    $winner = null;
    $failure = null;

    async(static function (Group $group) use ($tasks, &$winner, &$failure) {
        $handles = [];

        foreach ($tasks as $task) {
            $handles[] = $group->task(static function () use ($task, &$handles, &$winner, &$failure) {
                try {
                    $value = $task();
                } catch (\Throwable $error) {
                    if (Internal\Task::current()?->isCancellation($error) === true) {
                        throw $error;
                    }

                    if ($winner === null) {
                        if ($failure === null) {
                            $failure = $error;
                        } else {
                            Internal\addSuppressed($failure, $error);
                        }
                    }

                    return;
                }

                if ($winner === null) {
                    $winner = [$value];

                    foreach ($handles as $handle) {
                        $handle->cancel();
                    }
                }
            });
        }
    });

    if ($winner === null) {
        \assert($failure !== null);

        throw $failure;
    }

    return $winner[0];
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

    return $task->shield($body);
}

/**
 * @api
 * @throws Cancelled if the calling task was cancelled
 * @throws \Throwable if an exception is thrown into the waiting fiber
 */
function delay(Duration $duration): void
{
    $scope = scope();

    $suspension = new Suspension();
    $timerId = LOOP->watchTimer($duration, $suspension);

    try {
        $scope->waitFor($suspension);
    } finally {
        LOOP->cancel($timerId);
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
        LOOP->tick();

        return;
    }

    $scope = scope();

    $suspension = new Suspension();
    LOOP->queue($suspension);
    $scope->waitFor($suspension);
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
    return Internal\Task::timeout(
        limit: $limit,
        body: $body(...),
        onExpiry: static fn(Cancelled $cause) => throw new TimedOut($limit, $cause),
    );
}

/**
 * Returns the time left until the current task's nearest deadline, or zero after expiry.
 * Returns null outside a deadline or while the current task is shielded.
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
 * @return T|D
 * @throws Cancelled if the calling task was cancelled
 * @throws \Throwable if the body fails, a child failure goes unhandled, or the waiting fiber is interrupted
 */
function timeoutOr(Duration $limit, callable $body, mixed $default = null): mixed
{
    return Internal\Task::timeout(
        limit: $limit,
        body: $body(...),
        onExpiry: static fn() => $default,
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

/**
 * Runs the body on a loop-wide virtual clock shared by all overlapping calls.
 *
 * @api
 * @template T
 * @param callable(): T $body
 * @return T
 * @throws \Throwable if the body fails
 */
function virtualTime(callable $body): mixed
{
    return LOOP->virtualTime($body);
}

/**
 * Shuffles the loop's ready work at the start of each batch while the body runs.
 *
 * @api
 * @template T
 * @param callable(): T $body
 * @return T
 * @throws \LogicException if a randomized schedule is already active
 * @throws \Throwable if the body fails
 */
function randomizeSchedule(callable $body, int $seed): mixed
{
    return LOOP->randomizeSchedule($body, $seed);
}

/**
 * Returns monotonic time on the current loop.
 *
 * @api
 */
function now(): Duration
{
    return LOOP->now();
}

/**
 * Blocks the loop for the duration. Sleeps on real time or advances virtual time without yielding.
 *
 * @api
 * @throws \ValueError if the duration is negative
 * @throws TimeException if the deadline is outside the range of Time\Duration or the system sleep fails
 */
function block(Duration $duration): void
{
    LOOP->block($duration);
}

/**
 * Holds a permit until $fn returns or throws. Nested calls in the same fiber reuse the permit.
 *
 * @api
 * @template T
 * @param callable(): T $fn
 * @return T
 */
function synchronized(Semaphore $semaphore, callable $fn): mixed
{
    /** @var \WeakMap<Semaphore, FiberLocal<bool>> */
    static $holders = new \WeakMap();

    $held = $holders[$semaphore] ??= new FiberLocal(false);

    if ($held->get()) {
        return $fn();
    }

    $lock = $semaphore->acquire();

    try {
        return $held->with(true, $fn);
    } finally {
        $lock->release();
    }
}

/**
 * Like {@see synchronized()}, with reentrancy scoped to the semaphore and key.
 *
 * @api
 * @template T
 * @param callable(): T $fn
 * @return T
 */
function synchronizedKey(KeyedSemaphore $semaphore, int|string $key, callable $fn): mixed
{
    /** @var \WeakMap<KeyedSemaphore, FiberLocal<array<array-key, true>>> */
    static $holders = new \WeakMap();

    $held = $holders[$semaphore] ?? null;
    if ($held === null) {
        /** @var FiberLocal<array<array-key, true>> $held */
        $held = new FiberLocal([]);
        $holders[$semaphore] = $held;
    }

    $keys = $held->get();

    if (isset($keys[$key])) {
        return $fn();
    }

    $lock = $semaphore->acquire($key);
    $keys[$key] = true;

    try {
        return $held->with($keys, $fn);
    } finally {
        $lock->release();
    }
}

/**
 * Registers a callback in the current loop. It runs between fibers and must not suspend.
 * Multiple subscriptions to the same closure and signal call it once per delivery.
 * Call the returned closure in the subscribing loop to remove this subscription. Repeated calls are harmless.
 *
 * @api
 * @param positive-int $signal
 * @param \Closure(int): void $handler
 * @return \Closure(): void
 * @throws \LogicException without ext-pcntl
 */
function onSignal(int $signal, \Closure $handler): \Closure
{
    if (!\function_exists('pcntl_signal')) {
        throw new \LogicException('Signals need ext-pcntl.');
    }

    $id = LOOP->watchSignal($signal, $handler);

    return static function () use ($id) {
        LOOP->cancel($id);
    };
}
