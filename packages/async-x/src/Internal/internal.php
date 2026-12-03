<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Thesis\AsyncX\Cancelled;
use Thesis\AsyncX\Group;
use Thesis\AsyncX\ScopedValue;
use function Thesis\AsyncX\async;

/**
 * @internal
 */
\define(
    __NAMESPACE__ . '\LOOP',
    new \ReflectionClass(Loop::class)->newLazyProxy(Loop::get(...)),
);

/**
 * @internal
 * @var \WeakMap<\Fiber<*, *, *, *>, Task>
 */
const TASKS = new \WeakMap();

/**
 * Returns the current fiber or a stable key for {main}.
 * Fetch the key again after suspension to avoid keeping the fiber alive on its own stack.
 *
 * @internal
 * @return \Fiber<*, *, *, *>
 */
function fiberKey(): \Fiber
{
    /** @var \Fiber<*, *, *, *> */
    static $main = new \Fiber(static fn() => null);

    /** @var \Fiber<*, *, *, *> */
    return \Fiber::getCurrent() ?? $main;
}

/**
 * @internal
 * @var \WeakMap<Task|\Fiber<*, *, *, *>, \WeakMap<ScopedValue<*>, mixed>>
 */
const SCOPED_VALUES = new \WeakMap();

/**
 * @internal
 * @return Task|\Fiber<*, *, *, *>
 */
function scopedValueKey(): Task|\Fiber
{
    $fiber = fiberKey();

    return TASKS[$fiber] ?? $fiber;
}

/**
 * @internal
 * @param Task<*> $target
 */
function inheritScopedValues(Task $target): void
{
    if (\count(SCOPED_VALUES) === 0) {
        return;
    }

    $bindings = SCOPED_VALUES[scopedValueKey()] ?? null;

    if ($bindings !== null) {
        SCOPED_VALUES->offsetSet($target, $bindings);
    }
}

/**
 * @internal
 * @throws Cancelled if the current task is cancelled outside a shield
 */
function scope(): Scope
{
    $task = Task::current();
    $task?->throwIfCancelledUnlessShielded();

    return $task ?? Main::Instance;
}

/**
 * @internal
 * @var \WeakMap<\Throwable, array<int, \Throwable>> in the order of addition
 */
const SUPPRESSED = new \WeakMap();

/**
 * @internal
 */
function addSuppressed(\Throwable $primary, \Throwable $suppressed): void
{
    if ($suppressed === $primary) {
        return;
    }

    $errors = SUPPRESSED;
    $errors[$primary] ??= [];
    $errors[$primary][spl_object_id($suppressed)] = $suppressed;
}

/**
 * Removes the oldest entry. Advance the array cursor before deleting the entry so the next
 * dequeue starts at the next entry, even after many entries at the front have been removed.
 *
 * @internal
 * @template K of array-key
 * @template T
 * @param array<K, T> $queue
 * @return T|null
 */
function dequeue(array &$queue): mixed
{
    $key = key($queue);

    if ($key === null) {
        return null;
    }

    // @phpstan-ignore offsetAccess.notFound (key() returned the current entry.)
    $value = $queue[$key];
    next($queue);
    unset($queue[$key]);

    return $value;
}

/**
 * @internal
 */
const NULL_SENTINEL = new \stdClass();

/**
 * @internal
 * @return non-empty-string
 */
function nextWatcherId(): string
{
    /** @var non-empty-string */
    static $id = 'a';

    return $id = str_increment($id);
}

/**
 * `Thesis\AsyncX\some()` and `Thesis\AsyncX\race()`: $function names the caller in the error of too few tasks.
 *
 * @internal
 * @template K of array-key
 * @template T
 * @param non-empty-string $function
 * @param positive-int $count
 * @param array<K, callable(): T> $tasks
 * @return non-empty-array<K, T>
 * @throws \ValueError if there are fewer than $count tasks
 */
function some(string $function, int $count, array $tasks): array
{
    if ($count > \count($tasks)) {
        throw new \ValueError(\sprintf(
            '%s() needs at least %d %s, got %d.',
            $function,
            $count,
            $count === 1 ? 'task' : 'tasks',
            \count($tasks),
        ));
    }

    $results = [];
    $failure = null;

    async(static function (Group $group) use ($count, $tasks, &$results, &$failure) {
        $possibleSuccesses = \count($tasks);

        foreach ($tasks as $key => $task) {
            $group->task(static function () use (
                $key,
                $task,
                $group,
                $count,
                &$possibleSuccesses,
                &$results,
                &$failure,
            ) {
                try {
                    $value = $task();
                } catch (\Throwable $error) {
                    if (Task::current()?->isCancellation($error) === true) {
                        throw $error;
                    }

                    if (\count($results) === $count) {
                        return;
                    }

                    if ($failure === null) {
                        $failure = $error;
                    } else {
                        addSuppressed($failure, $error);
                    }

                    if (--$possibleSuccesses < $count) {
                        $group->cancelChildren();
                    }

                    return;
                }

                if (\count($results) === $count) {
                    return;
                }

                $results[$key] = $value;

                if (\count($results) === $count) {
                    $group->cancelChildren();
                }
            }, name: (string) $key);
        }
    });

    if (\count($results) < $count) {
        /** @var \Throwable $failure */
        throw $failure;
    }

    return $results;
}
