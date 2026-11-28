<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Time\Duration;
use const Thesis\AsyncX\Internal\LOOP;
use const Thesis\AsyncX\Internal\SUPPRESSED;

/**
 * @api
 *
 * @template T
 * @param callable(Group): T $body
 * @return Task<T>
 */
function task(callable $body): Task
{
    return Internal\Task::start($body);
}

/**
 * @api
 */
function delay(Duration $duration): void
{
    $suspension = new Internal\Suspension();

    $timer = LOOP->delay($duration, $suspension->resume(...));

    try {
        $task = Internal\Task::current();

        if ($task !== null) {
            $task->suspend($suspension);
        } else {
            $suspension->suspend();
        }
    } finally {
        $timer->cancel();
    }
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
