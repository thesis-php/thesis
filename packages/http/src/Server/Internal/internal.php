<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Http\Body\InMemory;
use Thesis\Http\BodyReader;
use Time\Duration;
use function Thesis\Async\async;
use function Thesis\Async\timeoutOr;
use const Thesis\Http\DEFAULT_BUFFER_LIMIT;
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

/**
 * Collects the remaining bytes. The caller owns the reader and closes it after using its trailers.
 *
 * @internal
 * @param non-negative-int $limit
 * @throws \OverflowException if the remaining payload exceeds the limit
 */
function collectBody(BodyReader $body, int $limit = DEFAULT_BUFFER_LIMIT): string
{
    $chunkSize = $body instanceof InMemory ? max(1, $limit) : 8192;
    $remaining = $limit;
    $bytes = '';

    while (($chunk = $body->read(max(1, min($chunkSize, $remaining)))) !== null) {
        $remaining -= \strlen($chunk);

        if ($remaining < 0) {
            throw new \OverflowException("The body exceeds {$limit} bytes.");
        }

        $bytes .= $chunk;
    }

    return $bytes;
}
