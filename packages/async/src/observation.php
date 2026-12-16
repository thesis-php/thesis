<?php

declare(strict_types=1);

namespace Thesis\Async;

use Thesis\Dispatcher;

/**
 * Observes tasks across the loop until the callback returns.
 * Listeners must not throw, suspend or change the task tree.
 * If $fn throws, the exception reaches the caller after the observer detaches.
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
