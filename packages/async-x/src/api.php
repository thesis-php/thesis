<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Thesis\AsyncX\Internal\TaskNode;
use Time\Duration;
use function Thesis\AsyncX\Internal\loop;

/**
 * @api
 *
 * @template T
 * @param callable(Group): T $body
 * @return T
 */
function async(callable $body): mixed
{
    return TaskNode::startRoot($body)->await();
}

/**
 * @api
 */
function delay(Duration $duration): void
{
    /** @var ?\Fiber<mixed, null, mixed, void> */
    $fiber = \Fiber::getCurrent();

    if ($fiber !== null) {
        loop()->delay($duration, $fiber->resume(...));

        \Fiber::suspend();

        return;
    }

    $elapsed = false;
    $loop = loop();
    $cancel = $loop->delay($duration, static function () use (&$elapsed) {
        $elapsed = true;
    });

    try {
        $loop->run(static function () use (&$elapsed) {
            return $elapsed;
        });
    } finally {
        $cancel->cancel();
    }
}
