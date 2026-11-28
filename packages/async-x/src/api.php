<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Thesis\AsyncX\Internal\TaskNode;
use Time\Duration;
use const Thesis\AsyncX\Internal\LOOP;

/**
 * @api
 *
 * @template T
 * @param callable(Group): T $body
 * @return Task<T>
 */
function task(callable $body): Task
{
    return TaskNode::start($body);
}

/**
 * @api
 */
function delay(Duration $duration): void
{
    /** @var ?\Fiber<mixed, null, mixed, void> */
    $fiber = \Fiber::getCurrent();

    if ($fiber !== null) {
        LOOP->delay($duration, $fiber->resume(...));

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
