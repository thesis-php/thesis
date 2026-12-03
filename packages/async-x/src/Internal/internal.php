<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Thesis\AsyncX\Cancelled;
use Thesis\AsyncX\ScopedValue;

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
 * @param Task|\Fiber<*, *, *, *> $target
 */
function inheritScopedValues(Task|\Fiber $target): void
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
