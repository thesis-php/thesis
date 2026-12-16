<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * Holds a permit until $fn returns or throws. Nested calls in the same fiber reuse the permit.
 * If $fn throws, the same exception reaches the caller.
 *
 * @api
 * @template T
 * @param callable(): T $fn
 * @return T
 * @throws Cancelled if cancellation interrupts the wait for a permit
 * @throws Deadlock if a top-level wait has no work left that can release a permit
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
 * If $fn throws, the same exception reaches the caller.
 *
 * @api
 * @template T
 * @param callable(): T $fn
 * @return T
 * @throws Cancelled if cancellation interrupts the wait for a permit
 * @throws Deadlock if a top-level wait has no work left that can release a permit for this key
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
