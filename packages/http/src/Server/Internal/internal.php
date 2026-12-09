<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\RouteMatch;
use Time\Duration;
use function Thesis\Async\async;
use function Thesis\Async\timeoutOr;
use const Thesis\Time\ZERO_DURATION;

/**
 * @internal
 * @var \WeakMap<Request, RouteMatch>
 */
const ROUTE_MATCHES = new \WeakMap();

/**
 * The characters allowed in a token (RFC 9110). A method and a field name are tokens.
 *
 * @internal
 */
const TOKEN_CHARS = '!#$%&\'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

/**
 * The bytes forbidden in a field value: DEL and every control character except the tab.
 *
 * @internal
 */
const FIELD_VALUE_FORBIDDEN_CHARS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F"
    . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

/**
 * @internal
 * @phpstan-assert-if-true =non-empty-string $value
 */
function isToken(string $value): bool
{
    return $value !== '' && strspn($value, TOKEN_CHARS) === \strlen($value);
}

/**
 * @internal
 */
function isFieldValue(string $value): bool
{
    return strcspn($value, FIELD_VALUE_FORBIDDEN_CHARS) === \strlen($value);
}

/**
 * A peer may send a line that is kilobytes long: an error message shows only the start of the line.
 *
 * @internal
 */
const QUOTE_LENGTH = 64;

/**
 * Prepares bytes from a peer or a caller for an error message: control characters are escaped,
 * so they never get into a log unescaped.
 *
 * @internal
 */
function quote(string $bytes): string
{
    if (\strlen($bytes) > QUOTE_LENGTH) {
        $bytes = substr($bytes, 0, QUOTE_LENGTH) . '...';
    }

    return '"' . addcslashes($bytes, "\0..\37\"\\\177..\377") . '"';
}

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
 * Returns the last suppressed error message without the function name.
 * Call error_clear_last() before that call.
 *
 * @internal
 * @param non-empty-string $default if the call raised nothing
 * @return non-empty-string
 */
function lastError(string $default): string
{
    $message = error_get_last()['message'] ?? '';
    $message = preg_replace('/^\w+\(\): /', '', $message) ?? $message;

    return $message === '' ? $default : $message;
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
