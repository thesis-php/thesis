<?php

declare(strict_types=1);

namespace Thesis\Time;

use Testo\Assert;
use Time\Duration;

const OUT_OF_RANGE = \PHP_INT_SIZE === 4
    ? 'Time\TimeException: The maximum representable range is 2_147_483_647 seconds (roughly 68 years)'
    : 'Time\TimeException: The maximum representable range is 9_223_372_035 seconds (roughly 292 years)';
const NOT_INT = 'Time\TimeException: The duration in this unit does not fit in int';

function assertDuration(Duration $actual, int $seconds, int $nanoseconds = 0, bool $negative = false): void
{
    Assert::same(
        actual: [$actual->seconds, $actual->nanoseconds, $actual->negative],
        expected: [$seconds, $nanoseconds, $negative],
    );
}

function signed(int $seconds, int $nanoseconds = 0, bool $negative = false): Duration
{
    $duration = Duration::fromSeconds($seconds, $nanoseconds);

    return $negative ? $duration->negate() : $duration;
}

/**
 * The outcome of a call as a string, the same for the polyfill copy and the class: "-0.250000000" for a duration,
 * "Exception: message < TypeError: message" for an exception and its previous ones.
 *
 * @param callable(): mixed $call
 */
function outcome(callable $call): string
{
    try {
        return describe($call());
    } catch (\Throwable $exception) {
        $outcome = '';

        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            $class = str_replace('Thesis\Time\Polyfill\\', 'Time\\', $cause::class);
            $outcome .= \sprintf('%s%s: %s', $outcome === '' ? '' : ' < ', $class, $cause->getMessage());
        }

        return $outcome;
    }
}

function describe(mixed $value): string
{
    if (\is_array($value)) {
        return '[' . implode(', ', array_map(describe(...), $value)) . ']';
    }

    if (\is_object($value) && property_exists($value, 'negative')) {
        /** @var object{seconds: int, nanoseconds: int, negative: bool} $value */
        return \sprintf(
            '%s%d.%s',
            $value->negative ? '-' : '',
            $value->seconds,
            str_pad((string) $value->nanoseconds, 9, '0', STR_PAD_LEFT),
        );
    }

    return var_export($value, true);
}

/**
 * Whether Time\Duration is the class of PHP 8.6, not the polyfill.
 */
function isNative(): bool
{
    $class = new \ReflectionClass(Duration::class);

    return $class->isInternal();
}

/**
 * Loads a copy of the polyfill as Thesis\Time\Polyfill\Duration, to compare it with the class of PHP 8.6
 * in one process: the original cannot be loaded there under its own name.
 *
 * @return class-string<Duration> the copy has the API of Duration, not its type
 */
function loadPolyfillCopy(): string
{
    $copy = 'Thesis\Time\Polyfill\Duration';

    if (!class_exists($copy, autoload: false)) {
        foreach (['TimeException', 'Duration'] as $class) {
            $code = file_get_contents(\sprintf('%s/polyfill/%s.php', \dirname(__DIR__), $class));
            \assert($code !== false);
            $file = tempnam(sys_get_temp_dir(), 'thesis-time-polyfill-');
            \assert($file !== false);
            file_put_contents($file, str_replace('namespace Time;', 'namespace Thesis\Time\Polyfill;', $code));

            try {
                require $file;
            } finally {
                unlink($file);
            }
        }
    }

    // @phpstan-ignore return.type (The tests use the renamed copy through the same API as Duration.)
    return $copy;
}
