<?php

declare(strict_types=1);

namespace Thesis\Time\Internal;

use Time\Duration;
use Time\TimeException;

/**
 * @internal
 */
const NANOSECONDS_PER_MICROSECOND = 1000;

/**
 * @internal
 */
const NANOSECONDS_PER_MILLISECOND = 1000 * NANOSECONDS_PER_MICROSECOND;

/**
 * @internal
 */
const NANOSECONDS_PER_SECOND = 1000 * NANOSECONDS_PER_MILLISECOND;

/**
 * @internal
 */
const MICROSECONDS_PER_SECOND = NANOSECONDS_PER_SECOND / NANOSECONDS_PER_MICROSECOND;

/**
 * @internal
 */
const MILLISECONDS_PER_SECOND = NANOSECONDS_PER_SECOND / NANOSECONDS_PER_MILLISECOND;

/**
 * @internal
 */
const SECONDS_PER_MINUTE = 60;

/**
 * @internal
 */
const SECONDS_PER_HOUR = 60 * SECONDS_PER_MINUTE;

/**
 * The longest `Time\Duration` in whole seconds, as the class has it: PHP_INT_MAX nanoseconds less a part of a second,
 * on 32-bit PHP the int $seconds.
 *
 * @internal
 */
const MAX_SECONDS = \PHP_INT_SIZE === 4 ? PHP_INT_MAX : 9_223_372_035;

/**
 * A number of parseDuration() with its unit, from the start of the subject. The micro sign (U+00B5) is what
 * formatDuration() and Go write, the Greek mu (U+03BC) looks the same.
 *
 * @internal
 */
const NUMBER_WITH_UNIT = '/([0-9]++\.?[0-9]*+|\.[0-9]++)(ns|us|' . "\u{B5}s|\u{3BC}s" . '|ms|s|m|h)/A';

/**
 * A value in units of 1 / $perSecond of a second: nanoseconds, microseconds, milliseconds.
 *
 * @internal
 * @param positive-int $perSecond a divisor of a billion
 * @throws \ValueError if the value is NAN or INF
 * @throws TimeException if the resulting duration is outside the range of `Time\Duration`
 */
function fromFractions(int|float $value, int $perSecond): Duration
{
    $nanosecondsPerUnit = intdiv(NANOSECONDS_PER_SECOND, $perSecond);

    if (\is_float($value)) {
        return FloatConversion::fromFloat($value, $nanosecondsPerUnit);
    }

    return fromParts(intdiv($value, $perSecond), $value % $perSecond * $nanosecondsPerUnit);
}

/**
 * A value in units of $secondsPerUnit seconds: seconds, minutes, hours.
 *
 * @internal
 * @param positive-int $secondsPerUnit
 * @throws \ValueError if the value is NAN or INF
 * @throws TimeException if the resulting duration is outside the range of `Time\Duration`
 */
function fromMultiples(int|float $value, int $secondsPerUnit): Duration
{
    if (\is_float($value)) {
        // A float on 32-bit PHP, of the same value: the multiplication rounds the same.
        return FloatConversion::fromFloat($value, $secondsPerUnit * NANOSECONDS_PER_SECOND);
    }

    return fromParts($value * $secondsPerUnit, 0);
}

/**
 * @internal
 * @param int|float $seconds a float is an int that overflowed in the arithmetic of the caller: a whole number,
 *     exact on 32-bit PHP, where a step back may return it into the range
 * @param int $nanoseconds a fraction of a second in nanoseconds, with the same sign as $seconds
 * @throws TimeException if the resulting duration is outside the range of `Time\Duration`
 */
function fromParts(int|float $seconds, int $nanoseconds): Duration
{
    $negative = $seconds < 0 || $nanoseconds < 0;
    // -PHP_INT_MIN is a float too.
    $magnitude = $negative ? -$seconds : $seconds;

    // Before the cast: a float beyond int does not convert.
    if ($magnitude > MAX_SECONDS) {
        throw outOfRange();
    }

    $duration = Duration::fromSeconds((int) $magnitude, abs($nanoseconds));

    return $negative ? $duration->negate() : $duration;
}

/**
 * The duration in whole units of 1 / $perSecond of a second: nanoseconds, microseconds, milliseconds.
 *
 * @internal
 * @param positive-int $perSecond a divisor of a billion
 * @throws TimeException on 32-bit PHP, if the result does not fit in int
 */
function toFractions(Duration $duration, int $perSecond, \RoundingMode $rounding): int
{
    $nanosecondsPerUnit = intdiv(NANOSECONDS_PER_SECOND, $perSecond);
    $remainder = $duration->nanoseconds % $nanosecondsPerUnit;

    return Rounding::roundQuotient(
        quotient: $duration->seconds * $perSecond + intdiv($duration->nanoseconds, $nanosecondsPerUnit),
        // Less than 2 billion: fits in int on 32-bit PHP too.
        half: $remainder === 0 ? null : $remainder * 2 <=> $nanosecondsPerUnit,
        negative: $duration->negative,
        rounding: $rounding,
    );
}

/**
 * The duration in whole units of $secondsPerUnit seconds: seconds, minutes, hours.
 *
 * @internal
 * @param positive-int $secondsPerUnit
 * @throws TimeException on 32-bit PHP, if the result does not fit in int
 */
function toMultiples(Duration $duration, int $secondsPerUnit, \RoundingMode $rounding): int
{
    $remainder = [$duration->seconds % $secondsPerUnit, $duration->nanoseconds];
    $half = [intdiv($secondsPerUnit, 2), $secondsPerUnit % 2 * intdiv(NANOSECONDS_PER_SECOND, 2)];

    return Rounding::roundQuotient(
        quotient: intdiv($duration->seconds, $secondsPerUnit),
        half: $remainder === [0, 0] ? null : $remainder <=> $half,
        negative: $duration->negative,
        rounding: $rounding,
    );
}

/**
 * The seconds of a Unix timestamp. Not getTimestamp(): on 32-bit PHP it throws outside of 1901 to 2038.
 *
 * @internal
 * @return int|float a float beyond int, on 32-bit PHP: exact below 2^53
 */
function timestamp(\DateTimeInterface $time): int|float
{
    $seconds = $time->format('U');
    // Mutation testing runs on 64-bit PHP, where every timestamp fits in int: the 32-bit tests cover it.
    // @infection-ignore CastFloat
    $float = (float) $seconds;

    // @infection-ignore GreaterThan, LessThan, LogicalOr
    return $float > PHP_INT_MAX || $float < PHP_INT_MIN ? $float : (int) $seconds;
}

/**
 * A whole number for a string: %s of a float has the 14 digits of the precision setting.
 *
 * @internal
 */
function whole(int|float $number): string
{
    return \is_float($number) ? \sprintf('%.0f', $number) : (string) $number;
}

/**
 * The same exception as Time\Duration throws, so a caller handles one kind.
 *
 * @internal
 */
function outOfRange(): TimeException
{
    return new TimeException(\PHP_INT_SIZE === 4
        ? 'The maximum representable range is 2_147_483_647 seconds (roughly 68 years)'
        : 'The maximum representable range is 9_223_372_035 seconds (roughly 292 years)');
}

/**
 * @internal
 * @param non-negative-int $whole
 * @param non-negative-int $fraction less than $unit
 * @param positive-int $unit a power of 10
 */
function decimal(int $whole, int $fraction, int $unit): string
{
    if ($fraction === 0) {
        return (string) $whole;
    }

    $digits = \strlen((string) $unit) - 1;

    return $whole . '.' . rtrim(str_pad((string) $fraction, $digits, '0', STR_PAD_LEFT), '0');
}
