<?php

declare(strict_types=1);

namespace Thesis\Async;

use Thesis\Async\Internal\Suspension;
use Time\Duration;
use Time\TimeException;
use function Thesis\Async\Internal\scope;
use const Thesis\Async\Internal\LOOP;

/**
 * Calls the callback once between tasks after the delay. An unreferenced timer alone cannot keep the loop waiting.
 * The returned closure cancels the timer. The callback must not suspend.
 *
 * @api
 * @param callable(): void $callback
 * @param-later-invoked-callable $callback
 * @return \Closure(): void
 * @throws TimeException if the deadline exceeds the range of the loop clock
 */
function onTimer(Duration $delay, callable $callback, bool $referenced = true): \Closure
{
    $id = LOOP->scheduleAfter($delay, $callback(...), $referenced);

    return static function () use ($id) {
        LOOP->cancel($id);
    };
}

/**
 * @api
 * @throws Cancelled if the calling task was cancelled
 * @throws TimeException if the deadline exceeds the range of the loop clock
 * @throws \Throwable if a loop callback throws while the top-level caller drives the loop
 */
function delay(Duration $duration): void
{
    $scope = scope();

    $suspension = new Suspension();
    $timerId = LOOP->scheduleAfter($duration, $suspension);

    try {
        $scope->waitFor($suspension);
    } finally {
        LOOP->cancel($timerId);
    }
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
