<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Time\Duration;
use function Thesis\Async\async;
use function Thesis\Async\timeoutOr;
use const Thesis\Time\ZERO_DURATION;

/**
 * @internal
 */
function decodeRequestPath(string $path): ?string
{
    if (str_contains($path, '%')) {
        if (preg_match('/%(?:2f|00|(?![a-f0-9]{2}))/i', $path) === 1) {
            return null;
        }
        $path = rawurldecode($path);
    }

    if (str_contains($path, "\0")) {
        return null;
    }

    return $path;
}

/**
 * With a zero timeout, let immediate I/O finish and cancel at the first wait.
 *
 * @internal
 * @template T
 * @template D
 * @param callable(): T $body
 * @param D $default
 * @return T|D
 */
function ioTimeoutOr(Duration $limit, callable $body, mixed $default = null): mixed
{
    if ($limit > ZERO_DURATION) {
        return timeoutOr($limit, $body, $default);
    }

    $result = $default;
    async(static function (Group $group) use ($body, &$result) {
        $task = $group->task(static function () use ($group, $body, &$result) {
            $group->cancelChildren();
            $result = $body();
        });

        try {
            $task->await();
        } catch (TaskCancelled) {
            // The probe explicitly cancelled itself.
        }
    });

    return $result;
}
