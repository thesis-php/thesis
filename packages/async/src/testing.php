<?php

declare(strict_types=1);

namespace Thesis\Async;

use const Thesis\Async\Internal\LOOP;

/**
 * Runs the body on a loop-wide virtual clock shared by all overlapping calls.
 * If the body throws, the same exception reaches the caller.
 *
 * @api
 * @template T
 * @param callable(): T $body
 * @return T
 */
function virtualTime(callable $body): mixed
{
    return LOOP->virtualTime($body);
}

/**
 * Shuffles the loop's ready work at the start of each batch while the body runs.
 * If the body throws, the same exception reaches the caller.
 *
 * @api
 * @template T
 * @param callable(): T $body
 * @return T
 * @throws \LogicException if a randomized schedule is already active
 */
function randomizeSchedule(callable $body, int $seed): mixed
{
    return LOOP->randomizeSchedule($body, $seed);
}
