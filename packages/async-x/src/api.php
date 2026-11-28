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
    /** @var ?\Fiber<mixed, null, mixed, void> */
    $fiber = \Fiber::getCurrent();

    if ($fiber !== null) {
        LOOP->delay($duration, Internal\resumeOnce($fiber));
        unset($fiber);

        \Fiber::suspend();

        return;
    }

    $elapsed = false;
    $cancel = LOOP->delay($duration, static function () use (&$elapsed) {
        $elapsed = true;
    });

    try {
        LOOP->run(static function () use (&$elapsed) {
            return $elapsed;
        });
    } finally {
        $cancel->cancel();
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
