<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Thesis\AsyncX\Cancelled;

/**
 * @internal
 * @var \WeakMap<\Fiber<*, *, *, *>, Task>
 */
const CURRENT_TASK = new \WeakMap();

/**
 * @internal
 * @var \WeakMap<\Throwable, array<int, \Throwable>> in the order of addition
 */
const SUPPRESSED = new \WeakMap();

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

/**
 * @internal
 */
const NULL_SENTINEL = new \stdClass();
