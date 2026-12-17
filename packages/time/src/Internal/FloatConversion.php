<?php

declare(strict_types=1);

namespace Thesis\Time\Internal;

use Time\Duration;
use Time\TimeException;

/**
 * @internal
 */
final class FloatConversion
{
    /**
     * $value units of $nanosecondsPerUnit, rounded to the nearest nanosecond, half away from zero. The value is
     * the argument of the caller, never a product: one that overflows to INF is a duration out of the range,
     * while INF given is a wrong argument.
     *
     * @throws \ValueError if the value is NAN or INF
     * @throws TimeException if the resulting duration is outside the range of `Time\Duration`
     */
    public static function fromFloat(float $value, int|float $nanosecondsPerUnit): Duration
    {
        if (!is_finite($value)) {
            // var_export(): PHP 8.5 warns when %s coerces NAN to a string.
            throw new \ValueError(\sprintf('A duration must be finite, %s given', var_export($value, return: true)));
        }

        $nanoseconds = self::roundHalfAwayFromZero($value * $nanosecondsPerUnit);

        // A finite value times the unit may overflow to INF, and fmod() of INF is NAN.
        if (!is_finite($nanoseconds)) {
            throw outOfRange();
        }

        $magnitude = abs($nanoseconds);
        // fmod() is exact. Above 2^62 nanoseconds a float is a multiple of 1024, an odd number of seconds is not:
        // the subtraction is off by up to 512 nanoseconds, so the quotient is rounded, not truncated.
        $fraction = fmod($magnitude, NANOSECONDS_PER_SECOND);
        $seconds = self::roundHalfAwayFromZero(($magnitude - $fraction) / NANOSECONDS_PER_SECOND);

        // Before the cast: a float beyond int does not convert.
        if ($seconds > MAX_SECONDS) {
            throw outOfRange();
        }

        $duration = Duration::fromSeconds((int) $seconds, (int) $fraction);

        // Negating a zero duration still gives zero.
        // @infection-ignore LessThan
        return $nanoseconds < 0 ? $duration->negate() : $duration;
    }

    /**
     * The duration in units of 1 / $perSecond of a second with a fraction: nanoseconds, microseconds, milliseconds.
     *
     * @param positive-int $perSecond a divisor of a billion
     */
    public static function toFractions(Duration $duration, int $perSecond): float
    {
        $nanosecondsPerUnit = intdiv(NANOSECONDS_PER_SECOND, $perSecond);

        return self::toUnits(
            duration: $duration,
            nanosecondsPerUnit: $nanosecondsPerUnit,
            wholeUnits: $duration->seconds * $perSecond + intdiv($duration->nanoseconds, $nanosecondsPerUnit),
            remainderNanoseconds: $duration->nanoseconds % $nanosecondsPerUnit,
        );
    }

    /**
     * The duration in units of $secondsPerUnit seconds with a fraction: seconds, minutes, hours.
     *
     * @param positive-int $secondsPerUnit
     */
    public static function toMultiples(Duration $duration, int $secondsPerUnit): float
    {
        $remainder = $duration->seconds % $secondsPerUnit * NANOSECONDS_PER_SECOND + $duration->nanoseconds;

        return self::toUnits(
            duration: $duration,
            nanosecondsPerUnit: $secondsPerUnit * NANOSECONDS_PER_SECOND,
            wholeUnits: intdiv($duration->seconds, $secondsPerUnit),
            remainderNanoseconds: $remainder,
        );
    }

    /**
     * Not round(): before PHP 8.4 it rounds to 15 significant digits first, so 0.49999999999999994 becomes 1,
     * and returns a value of 1e15 and above with its fraction, which a cast to int then drops.
     */
    private static function roundHalfAwayFromZero(float $value): float
    {
        $magnitude = abs($value);
        // Only PHP before 8.4 exposes the difference with round(). DurationFactoriesTest covers it there.
        // @infection-ignore RoundingFamily
        $whole = floor($magnitude);
        // Exact: a float less its floor. A fraction exists only below 2^52, where adding 1 is exact too.
        $rounded = $magnitude - $whole >= 0.5 ? $whole + 1 : $whole;

        // Both signs of zero produce the same duration.
        // @infection-ignore LessThan
        return $value < 0 ? -$rounded : $rounded;
    }

    /**
     * The duration as a float of units of $nanosecondsPerUnit, given also as whole units and a remainder.
     * The products wider than int on 32-bit PHP are floats, exact below 2^53.
     */
    private static function toUnits(
        Duration $duration,
        int|float $nanosecondsPerUnit,
        int|float $wholeUnits,
        int|float $remainderNanoseconds,
    ): float {
        $nanoseconds = $duration->seconds * NANOSECONDS_PER_SECOND + $duration->nanoseconds;

        // Below 2^53 (104 days) a float holds the nanoseconds exactly, and one division rounds to the nearest float.
        // Above, they are rounded, so the whole units stay exact and only the fraction adds a rounding.
        $units = $nanoseconds < 2.0 ** 53
            ? $nanoseconds / $nanosecondsPerUnit
            : $wholeUnits + $remainderNanoseconds / $nanosecondsPerUnit;

        return $duration->negative ? -$units : $units;
    }
}
