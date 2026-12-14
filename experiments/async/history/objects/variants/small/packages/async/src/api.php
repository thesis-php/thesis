<?php

declare(strict_types=1);

namespace Thesis\Async;

use Thesis\Async\Internal\Suspension;
use Thesis\Dispatcher;
use Time\Duration;
use Time\TimeException;
use function Thesis\Async\Internal\scope;
use const Thesis\Async\Internal\LOOP;
use const Thesis\Async\Internal\SUPPRESSED;

/**
 * Observes tasks across the loop until the callback returns.
 * Listeners must not throw, suspend or change the task tree.
 *
 * @api
 * @template T
 * @param callable(): T $fn
 * @return T
 */
function observe(Dispatcher $dispatcher, callable $fn): mixed
{
    $detach = attachObserver($dispatcher);

    try {
        return $fn();
    } finally {
        $detach();
    }
}

/**
 * Observes tasks across the loop until the returned closure is called.
 * Listeners must not throw, suspend or change the task tree.
 *
 * @api
 * @return \Closure(): void
 */
function attachObserver(Dispatcher $dispatcher): \Closure
{
    return Internal\Tracer::attach($dispatcher);
}

/**
 * Runs a non-suspending callback between tasks in the next batch of ready work.
 *
 * @api
 * @param callable(): void $callback
 */
function queue(callable $callback): void
{
    LOOP->queue($callback(...));
}

/**
 * Runs the body with its own group and returns its result after the group finishes.
 *
 * @api
 * @template T
 * @param callable(Group): T $body
 * @param ?non-empty-string $label
 * @return T
 * @throws \Throwable if the body or an unhandled child task fails
 */
function async(callable $body, ?string $label = null): mixed
{
    return Internal\Task::async($body(...), $label);
}

/**
 * Runs the tasks concurrently and returns their results in input order.
 * The first failure cancels the remaining tasks and waits for their cleanup.
 *
 * @api
 * @template K of array-key
 * @template T
 * @param array<K, callable(Group): T> $tasks
 * @return array<K, T>
 */
function all(array $tasks): array
{
    $handles = async(static function (Group $group) use ($tasks) {
        $handles = [];

        foreach ($tasks as $key => $task) {
            $handles[$key] = $group->task($task, label: $key === '' ? null : (string) $key);
        }

        return $handles;
    });

    return array_map(static fn(Task $handle) => $handle->await(), $handles);
}

/**
 * Returns one outcome per task, preserving the input keys and order.
 *
 * @api
 * @template K of array-key
 * @template T
 * @param array<K, callable(Group): T> $tasks
 * @return array<K, Settled<T>>
 */
function allSettled(array $tasks): array
{
    /** @var array<K, Settled<T>> */
    return async(static function (Group $group) use ($tasks) {
        $handles = [];

        foreach ($tasks as $key => $task) {
            $handles[$key] = $group->task(static function () use ($task, $key) {
                try {
                    return Settled::success(async($task, label: $key === '' ? null : (string) $key));
                } catch (\Throwable $error) {
                    return Settled::failure($error);
                }
            });
        }

        $outcomes = [];

        foreach ($handles as $key => $handle) {
            $outcomes[$key] = $handle->await();
        }

        return $outcomes;
    });
}

/**
 * Returns the first $count successful results in completion order, with their original keys.
 * Cancels and joins the remaining tasks. For example, wait for two replicas out of three.
 *
 * If $count successes become impossible, cancels and joins the remaining tasks and rethrows
 * the first failure. Pass it to `suppressed()` for other failures, including failures during cancellation.
 * On success, failures are discarded.
 *
 * @api
 * @template K of array-key
 * @template T
 * @param positive-int $count
 * @param array<K, callable(Group): T> $tasks
 * @return non-empty-array<K, T>
 * @throws \ValueError if there are fewer than $count tasks: the failure would be known before anything runs
 */
function some(int $count, array $tasks): array
{
    return Internal\some(function: 'some', count: $count, tasks: $tasks);
}

/**
 * Returns the first success after cancelling and joining the remaining tasks.
 * If every task fails, throws the first failure with the rest available through suppressed().
 *
 * @api
 * @template T
 * @param non-empty-array<callable(Group): T> $tasks
 * @return T
 */
function race(array $tasks): mixed
{
    return array_first(Internal\some(function: 'race', count: 1, tasks: $tasks));
}

/**
 * Bounded concurrency: calls $fn for every item, at most $concurrency at a time. $fn gets the value, not the key.
 *
 * Items are processed by at most $concurrency tasks, not by a task per item: a task takes the next item
 * once it is done with the previous one, so consecutive calls of $fn may share a fiber. A task is started
 * only when an item finds the running ones busy.
 *
 * $items is iterated by these tasks, one at a time, so a generator may suspend (for example, to fetch the next page).
 * The next item is pulled only once a task is free for it, and never after a failure.
 * The first failure cancels the rest and is rethrown.
 *
 * @api
 * @template T
 * @param iterable<mixed, T> $items
 * @param positive-int $concurrency
 * @param callable(T): mixed $fn
 */
function each(iterable $items, int $concurrency, callable $fn): void
{
    Internal\Workers::run($items, $concurrency, static fn(mixed $item) => $fn($item));
}

/**
 * {@see each()} that collects the results. Keys are preserved, and so is the order of $items.
 *
 * @api
 * @template K of array-key
 * @template T
 * @template R
 * @param iterable<K, T> $items
 * @param positive-int $concurrency
 * @param callable(T): R $fn
 * @return array<K, R>
 */
function map(iterable $items, int $concurrency, callable $fn): array
{
    $results = [];

    Internal\Workers::run($items, $concurrency, static function (mixed $item, mixed $key) use ($fn, &$results) {
        /** @var T $item */
        /** @var K $key */
        // Reserve the key in input order. Each occurrence gets its own cell when a key repeats.
        $results[$key] = &$result;
        $result = $fn($item);
    });

    /** @var array<K, R> Every reserved null has been replaced by a result, or the group has thrown. */
    return $results;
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
 * Calls the callback once between tasks after the delay. An unreferenced timer alone cannot keep the loop waiting.
 * The returned closure cancels the timer. The callback must not suspend.
 *
 * @api
 * @param callable(): void $callback
 * @return \Closure(): void
 * @throws TimeException if the deadline exceeds the range of the loop clock
 */
function timer(Duration $delay, callable $callback, bool $referenced = true): \Closure
{
    $id = LOOP->scheduleAfter($delay, $callback(...), $referenced);

    return static function () use ($id) {
        LOOP->cancel($id);
    };
}

/**
 * @api
 * @throws Cancelled if the calling task was cancelled
 * @throws \Throwable if an exception is thrown into the waiting fiber
 */
function delay(Duration $duration): void
{
    $scope = scope();

    $suspension = new Suspension(loopWait: true);
    $timerId = LOOP->scheduleAfter($duration, $suspension);

    try {
        $scope->waitFor($suspension);
    } finally {
        LOOP->cancel($timerId);
    }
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
 * @throws \Throwable if the body fails, a child failure goes unhandled, or the waiting fiber is interrupted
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
 * @param ?non-empty-string $label
 * @return T|D
 * @throws Cancelled if the calling task was cancelled
 * @throws \Throwable if the body fails, a child failure goes unhandled, or the waiting fiber is interrupted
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
        /** @var FiberLocal<array<array-key, true>> */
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
 * @throws \RuntimeException if the signal cannot be caught or the loop cannot open its signal pipe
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

/**
 * Waits for the first of the requested signals and returns its number.
 *
 * @api
 * @param positive-int $signal
 * @param positive-int ...$signals
 * @throws \LogicException without ext-pcntl
 */
function awaitSignal(int $signal, int ...$signals): int
{
    return trapSignals([$signal, ...$signals], static fn(SignalTrap $trap) => $trap->receive());
}

/**
 * Waits for SIGINT or SIGTERM and returns the signal received.
 *
 * @api
 * @throws \LogicException without ext-pcntl
 */
function awaitShutdownSignal(): int
{
    if (!\function_exists('pcntl_signal')) {
        throw new \LogicException('Signals need ext-pcntl.');
    }

    return awaitSignal(SIGINT, SIGTERM);
}

/**
 * Subscribes before calling $fn and releases every subscription when $fn exits.
 *
 * @api
 * @template T
 * @param non-empty-array<positive-int> $signals
 * @param callable(SignalTrap): T $fn
 * @return T
 * @throws \LogicException without ext-pcntl
 * @throws \Throwable if $fn throws
 */
function trapSignals(array $signals, callable $fn): mixed
{
    return SignalTrap::trap($signals, $fn);
}
