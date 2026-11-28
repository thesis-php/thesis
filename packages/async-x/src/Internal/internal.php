<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

/**
 * @internal
 */
\define(
    __NAMESPACE__ . '\LOOP',
    new \ReflectionClass(Loop::class)->newLazyProxy(Loop::get(...)),
);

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
 * @param \Fiber<*, *, *, *> $fiber
 * @return \Closure(): void
 */
function resumeOnce(\Fiber $fiber): \Closure
{
    return static function () use (&$fiber): void {
        if ($fiber !== null) {
            $waitingFiber = $fiber;
            $fiber = null;
            $waitingFiber->resume();
        }
    };
}
