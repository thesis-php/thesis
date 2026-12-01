<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Thesis\AsyncX\Cancelled;
use Thesis\AsyncX\KeyedSemaphore;
use Thesis\AsyncX\Lock;
use Thesis\AsyncX\Semaphore;

/**
 * @internal
 * @var \WeakMap<object, Task>
 */
const CURRENT_TASK = new \WeakMap();

/**
 * @internal
 * @var \WeakMap<\Throwable, array<int, \Throwable>> in the order of addition
 */
const SUPPRESSED = new \WeakMap();

/**
 * @internal
 * @throws Cancelled if the current task is cancelled outside a shield
 */
function scope(): Main|Task
{
    $task = Task::current();
    $task?->throwIfCancelledUnlessShielded();

    return $task ?? Main::Instance;
}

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
 * @internal
 */
function fiberKey(): object
{
    /** @var \stdClass */
    static $main = new \stdClass();

    return \Fiber::getCurrent() ?? $main;
}

/**
 * Records the lock for reentrant calls and releases it when $fn exits.
 *
 * @internal
 * @template TKey
 * @template T
 * @param \ArrayAccess<TKey, Lock> $locks the locks the current fiber holds
 * @param TKey $key
 * @param callable(): T $fn
 * @return T
 */
function holding(\ArrayAccess $locks, mixed $key, Lock $lock, callable $fn): mixed
{
    $locks[$key] = $lock;

    try {
        return $fn();
    } finally {
        // Forgotten before the release: if it throws, the fiber must not stay a holder that takes no lock.
        unset($locks[$key]);
        $lock->release();
    }
}

/**
 * Locks taken by `Thesis\AsyncX\synchronized()`, per fiber ({@see fiberKey()}).
 *
 * @internal
 * @var \WeakMap<object, \WeakMap<Semaphore, Lock>>
 */
const HELD_LOCKS = new \WeakMap();

/**
 * Locks taken by `Thesis\AsyncX\synchronizedKey()`, per fiber and key.
 *
 * @internal
 * @var \WeakMap<object, \WeakMap<KeyedSemaphore, \ArrayObject<array-key, Lock>>>
 */
const HELD_KEYED_LOCKS = new \WeakMap();

/**
 * Removes the oldest waiter. Advance the array cursor before deleting its entry so the next
 * dequeue starts at the next waiter, even after many entries at the front have been removed.
 *
 * @internal
 * @template T
 * @param array<int, T> $waiters
 * @return T|null
 */
function dequeueWaiter(array &$waiters): mixed
{
    $id = key($waiters);

    if ($id === null) {
        return null;
    }

    // @phpstan-ignore offsetAccess.notFound (key() returned the current entry.)
    $waiter = $waiters[$id];
    next($waiters);
    unset($waiters[$id]);

    return $waiter;
}
