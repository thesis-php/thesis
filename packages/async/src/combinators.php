<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * Runs the tasks concurrently and returns their results in input order.
 * The first failure cancels the remaining tasks and waits for their cleanup.
 *
 * @api
 * @template K of array-key
 * @template T
 * @param array<K, callable(Group): T> $tasks
 * @return array<K, T>
 * @throws Cancelled if the calling task was cancelled
 * @throws TaskCancelled if the group cancels this call
 * @throws \Throwable if an input task or its child fails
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
 * Cancelling the entire call leaves no array of outcomes to return.
 *
 * @api
 * @template K of array-key
 * @template T
 * @param array<K, callable(Group): T> $tasks
 * @return array<K, Settled<T>>
 * @throws Cancelled if the calling task was cancelled
 * @throws TaskCancelled if the group cancels this call
 * @throws Deadlock if the loop runs out of work before the top-level call finishes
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
 * @throws Cancelled if the calling task was cancelled
 * @throws TaskCancelled if the group cancels this call
 * @throws \Throwable the first failure if fewer than $count tasks can succeed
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
 * @throws Cancelled if the calling task was cancelled
 * @throws TaskCancelled if the group cancels this call
 * @throws \Throwable the first failure if every task fails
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
 * @throws Cancelled if the calling task was cancelled
 * @throws TaskCancelled if the group cancels this call
 * @throws \Throwable if iteration, $fn or a child task fails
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
 * @throws Cancelled if the calling task was cancelled
 * @throws TaskCancelled if the group cancels this call
 * @throws \Throwable if iteration, $fn or a child task fails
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
