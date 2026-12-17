<?php

declare(strict_types=1);

namespace Thesis\Time;

use Thesis\Time\Internal\FloatConversion;
use Thesis\Time\Internal\Rounding;
use Time\Duration;
use Time\TimeException;
use function Thesis\Time\Internal\decimal;
use function Thesis\Time\Internal\fromFractions;
use function Thesis\Time\Internal\fromMultiples;
use function Thesis\Time\Internal\fromParts;
use function Thesis\Time\Internal\outOfRange;
use function Thesis\Time\Internal\timestamp;
use function Thesis\Time\Internal\toFractions;
use function Thesis\Time\Internal\toMultiples;
use function Thesis\Time\Internal\whole;
use const Thesis\Time\Internal\MAX_SECONDS;
use const Thesis\Time\Internal\MICROSECONDS_PER_SECOND;
use const Thesis\Time\Internal\MILLISECONDS_PER_SECOND;
use const Thesis\Time\Internal\NANOSECONDS_PER_MICROSECOND;
use const Thesis\Time\Internal\NANOSECONDS_PER_MILLISECOND;
use const Thesis\Time\Internal\NANOSECONDS_PER_SECOND;
use const Thesis\Time\Internal\NUMBER_WITH_UNIT;
use const Thesis\Time\Internal\SECONDS_PER_HOUR;
use const Thesis\Time\Internal\SECONDS_PER_MINUTE;

require_once \dirname(__DIR__) . '/polyfill/load.php';

/** @api */
\define('Thesis\Time\ZERO_DURATION', Duration::fromSeconds(0));

/**
 * Unlike Duration::fromNanoseconds(), takes a negative value.
 *
 * @api
 * @throws TimeException if the resulting duration is outside the range of `Time\Duration`
 */
function ns(int $nanoseconds): Duration
{
    return fromFractions($nanoseconds, NANOSECONDS_PER_SECOND);
}

/**
 * Reads an integer count of nanoseconds with an optional sign and leading zeros.
 *
 * @api
 * @throws TimeException if the string is not a decimal integer or the duration is out of range
 */
function fromNsString(string $nanoseconds): Duration
{
    if (preg_match('/\A[+-]?[0-9]+\z/', $nanoseconds) !== 1) {
        throw new TimeException('Expected decimal nanoseconds');
    }

    $digits = ltrim($nanoseconds, '+-0');
    $seconds = substr($digits, 0, -9);
    $maximum = (string) MAX_SECONDS;

    if (\strlen($seconds) > \strlen($maximum)
        || (\strlen($seconds) === \strlen($maximum) && strcmp($seconds, $maximum) > 0)
    ) {
        throw outOfRange();
    }

    $duration = Duration::fromSeconds((int) $seconds, (int) substr($digits, -9));

    return $nanoseconds[0] === '-' ? $duration->negate() : $duration;
}

/**
 * Unlike Duration::fromMicroseconds(), takes a negative value and a float, rounded to the nearest nanosecond,
 * half away from zero.
 *
 * @api
 * @throws \ValueError if the value is NAN or INF
 * @throws TimeException if the resulting duration is outside the range of `Time\Duration`
 */
function us(int|float $microseconds): Duration
{
    return fromFractions($microseconds, MICROSECONDS_PER_SECOND);
}

/**
 * Unlike Duration::fromMilliseconds(), takes a negative value and a float, rounded to the nearest nanosecond,
 * half away from zero.
 *
 * @api
 * @throws \ValueError if the value is NAN or INF
 * @throws TimeException if the resulting duration is outside the range of `Time\Duration`
 */
function ms(int|float $milliseconds): Duration
{
    return fromFractions($milliseconds, MILLISECONDS_PER_SECOND);
}

/**
 * Unlike Duration::fromSeconds(), takes a negative value and a float, rounded to the nearest nanosecond,
 * half away from zero.
 *
 * @api
 * @throws \ValueError if the value is NAN or INF
 * @throws TimeException if the resulting duration is outside the range of `Time\Duration`
 */
function sec(int|float $seconds): Duration
{
    return fromMultiples($seconds, 1);
}

/**
 * Unlike Duration::fromMinutes(), takes a negative value and a float, rounded to the nearest nanosecond,
 * half away from zero.
 *
 * @api
 * @throws \ValueError if the value is NAN or INF
 * @throws TimeException if the resulting duration is outside the range of `Time\Duration`
 */
function minutes(int|float $minutes): Duration
{
    return fromMultiples($minutes, SECONDS_PER_MINUTE);
}

/**
 * Unlike Duration::fromHours(), takes a negative value and a float, rounded to the nearest nanosecond,
 * half away from zero.
 *
 * @api
 * @throws \ValueError if the value is NAN or INF
 * @throws TimeException if the resulting duration is outside the range of `Time\Duration`
 */
function hours(int|float $hours): Duration
{
    return fromMultiples($hours, SECONDS_PER_HOUR);
}

/**
 * `duration()` converts each part using the matching unit function and adds the results.
 * For example, `duration(minutes: 1, sec: 30)` returns 90 seconds.
 *
 * @api
 * @throws \ValueError if a part is NAN or INF
 * @throws TimeException if the resulting duration is outside the range of `Time\Duration`
 */
function duration(
    int|float $hours = 0,
    int|float $minutes = 0,
    int|float $sec = 0,
    int|float $ms = 0,
    int|float $us = 0,
    int $ns = 0,
): Duration {
    return hours($hours)
        ->add(minutes($minutes))
        ->add(sec($sec))
        ->add(ms($ms))
        ->add(us($us))
        ->add(ns($ns))
    ;
}

/**
 * Exact: on 64-bit PHP every Duration fits in int nanoseconds.
 *
 * @api
 * @throws TimeException if the duration's magnitude exceeds PHP_INT_MAX nanoseconds on 32-bit PHP (about 2.1 seconds)
 */
function toNs(Duration $duration): int
{
    return Rounding::roundQuotient(
        quotient: $duration->seconds * NANOSECONDS_PER_SECOND + $duration->nanoseconds,
        half: null,
        negative: $duration->negative,
        rounding: \RoundingMode::TowardsZero,
    );
}

/**
 * Writes the exact count of nanoseconds as a decimal integer.
 *
 * @api
 * @return numeric-string
 */
function toNsString(Duration $duration): string
{
    $digits = $duration->seconds === 0
        ? (string) $duration->nanoseconds
        : \sprintf('%d%09d', $duration->seconds, $duration->nanoseconds);

    // @phpstan-ignore return.type (The result contains only decimal digits with an optional leading minus sign.)
    return $duration->negative ? '-' . $digits : $digits;
}

/**
 * Whole microseconds.
 *
 * @api
 * @throws TimeException if the rounded magnitude exceeds PHP_INT_MAX microseconds on 32-bit PHP (about 35 minutes)
 */
function toUs(Duration $duration, \RoundingMode $rounding): int
{
    return toFractions($duration, MICROSECONDS_PER_SECOND, $rounding);
}

/**
 * Whole milliseconds.
 *
 * @api
 * @throws TimeException if the rounded magnitude exceeds PHP_INT_MAX milliseconds on 32-bit PHP (about 24 days)
 */
function toMs(Duration $duration, \RoundingMode $rounding): int
{
    return toFractions($duration, MILLISECONDS_PER_SECOND, $rounding);
}

/**
 * Whole seconds, see toSecFloat() for a fraction.
 *
 * @api
 * @throws TimeException if the rounded magnitude exceeds PHP_INT_MAX seconds on 32-bit PHP
 */
function toSec(Duration $duration, \RoundingMode $rounding): int
{
    return toMultiples($duration, 1, $rounding);
}

/**
 * Whole minutes.
 *
 * @api
 */
function toMinutes(Duration $duration, \RoundingMode $rounding): int
{
    return toMultiples($duration, SECONDS_PER_MINUTE, $rounding);
}

/**
 * Whole hours.
 *
 * @api
 */
function toHours(Duration $duration, \RoundingMode $rounding): int
{
    return toMultiples($duration, SECONDS_PER_HOUR, $rounding);
}

/**
 * Nanoseconds as a float: exact up to 2^53 (104 days), and never throws, unlike toNs() on 32-bit PHP.
 *
 * @api
 */
function toNsFloat(Duration $duration): float
{
    return FloatConversion::toFractions($duration, NANOSECONDS_PER_SECOND);
}

/**
 * Microseconds with a fraction.
 *
 * @api
 */
function toUsFloat(Duration $duration): float
{
    return FloatConversion::toFractions($duration, MICROSECONDS_PER_SECOND);
}

/**
 * Milliseconds with a fraction.
 *
 * @api
 */
function toMsFloat(Duration $duration): float
{
    return FloatConversion::toFractions($duration, MILLISECONDS_PER_SECOND);
}

/**
 * Seconds with a fraction, for APIs that take float seconds, like the timeout of `stream_socket_client()`.
 *
 * @api
 */
function toSecFloat(Duration $duration): float
{
    return FloatConversion::toMultiples($duration, 1);
}

/**
 * Minutes with a fraction.
 *
 * @api
 */
function toMinutesFloat(Duration $duration): float
{
    return FloatConversion::toMultiples($duration, SECONDS_PER_MINUTE);
}

/**
 * Hours with a fraction.
 *
 * @api
 */
function toHoursFloat(Duration $duration): float
{
    return FloatConversion::toMultiples($duration, SECONDS_PER_HOUR);
}

/**
 * @api
 */
function isZero(Duration $duration): bool
{
    return $duration->seconds === 0 && $duration->nanoseconds === 0;
}

/**
 * Unlike Duration::multiplyBy(), takes a negative and a float factor. An int factor is exact. A float one multiplies
 * the nanoseconds as a float, which holds each of them below 2^53 (104 days), and the product is rounded
 * to the nearest nanosecond, half away from zero.
 *
 * @api
 * @throws \ValueError if the factor is NAN or INF
 * @throws TimeException if the resulting duration is outside the range of `Time\Duration`
 */
function multiply(Duration $duration, int|float $factor): Duration
{
    // PHP_INT_MIN goes with the floats: multiplyBy() takes a magnitude, and it has none in int.
    if (\is_float($factor) || $factor === PHP_INT_MIN) {
        // On 64-bit PHP fromFloat() converts this int to float. On 32-bit PHP it is already the same float.
        // The product of the seconds is exact (a multiple of 2^9 below 2^61), so only the sum is rounded.
        $nanoseconds = $duration->seconds * NANOSECONDS_PER_SECOND + $duration->nanoseconds;

        // The factor is the value and the nanoseconds are its unit, see FloatConversion::fromFloat().
        return FloatConversion::fromFloat($factor, $duration->negative ? -$nanoseconds : $nanoseconds);
    }

    return $factor >= 0 ? $duration->multiplyBy($factor) : $duration->multiplyBy(-$factor)->negate();
}

/**
 * How many times $divisor fits in $dividend, with a fraction: a progress, a rate, the intervals that have passed.
 * The nearest float while both durations are below 2^53 ns (104 days), a few units in the last place off above.
 *
 * @api
 * @throws \DivisionByZeroError if $divisor is zero
 */
function ratio(Duration $dividend, Duration $divisor): float
{
    // The nanoseconds, not the float seconds, which are rounded already: 0.3 / 0.1 is 2.9999999999999996.
    return toNsFloat($dividend) / toNsFloat($divisor);
}

/**
 * This function rounds the duration to a multiple of the unit, as Go's Duration.Round() and
 * Duration.Truncate() do:
 * roundDurationTo($elapsed, ms(1), RoundingMode::HalfAwayFromZero) makes 1.234567891s 1.235s.
 *
 * @api
 * @param Duration $unit positive, of any length: 1ms, 1.5s, 5m
 * @throws \ValueError if the unit is not positive
 * @throws TimeException if the resulting duration is outside the range of `Time\Duration`
 */
function roundDurationTo(Duration $duration, Duration $unit, \RoundingMode $rounding): Duration
{
    $step = Rounding::step($duration->seconds, $duration->nanoseconds, $duration->negative, $unit, $rounding);
    $magnitude = $duration->absolute()->add($step);

    return $duration->negative ? $magnitude->negate() : $magnitude;
}

/**
 * Like Duration.String() of Go: 1h2m3.5s, 1m0s, 1.5s, 2.5ms, 1µs, 15ns, 0s, -1.5s.
 *
 * @api
 */
function formatDuration(Duration $duration): string
{
    $sign = $duration->negative ? '-' : '';

    if ($duration->seconds === 0) {
        $nanoseconds = $duration->nanoseconds;

        return $sign . match (true) {
            $nanoseconds === 0 => '0s',
            $nanoseconds < NANOSECONDS_PER_MICROSECOND => $nanoseconds . 'ns',
            $nanoseconds < NANOSECONDS_PER_MILLISECOND => decimal(
                whole: intdiv($nanoseconds, NANOSECONDS_PER_MICROSECOND),
                fraction: $nanoseconds % NANOSECONDS_PER_MICROSECOND,
                unit: NANOSECONDS_PER_MICROSECOND,
            ) . 'µs',
            default => decimal(
                whole: intdiv($nanoseconds, NANOSECONDS_PER_MILLISECOND),
                fraction: $nanoseconds % NANOSECONDS_PER_MILLISECOND,
                unit: NANOSECONDS_PER_MILLISECOND,
            ) . 'ms',
        };
    }

    $hours = intdiv($duration->seconds, SECONDS_PER_HOUR);
    $minutes = intdiv($duration->seconds % SECONDS_PER_HOUR, SECONDS_PER_MINUTE);
    $seconds = decimal($duration->seconds % SECONDS_PER_MINUTE, $duration->nanoseconds, NANOSECONDS_PER_SECOND);

    return $sign . match (true) {
        $hours > 0 => "{$hours}h{$minutes}m{$seconds}s",
        $minutes > 0 => "{$minutes}m{$seconds}s",
        default => "{$seconds}s",
    };
}

/**
 * This function reverses formatDuration(). It accepts Go's time.ParseDuration() syntax, such as 1h30m,
 * 1.5s, 250ms, -15ns and 0.
 * Numbers with a unit each (h, m, s, ms, us or µs, ns) after an optional sign, a fraction in any of them,
 * nothing in between. A number is a float converted like the function of its unit: parseDuration('1.5h')
 * is hours(1.5). So a fraction of a nanosecond is rounded, while Go drops it, and a number is as precise
 * as a float, to 15 significant digits.
 *
 * @api
 * @throws TimeException if the string is not such a duration or is out of the range of Duration
 */
function parseDuration(string $string): Duration
{
    $negative = str_starts_with($string, '-');
    $offset = $negative || str_starts_with($string, '+') ? 1 : 0;
    $duration = ZERO_DURATION;

    // Only zero has no unit.
    if (substr($string, $offset) === '0') {
        return $duration;
    }

    $length = \strlen($string);

    do {
        if (preg_match(NUMBER_WITH_UNIT, $string, $match, offset: $offset) !== 1) {
            throw new TimeException(\sprintf(
                'A duration must be like 1h30m, 1.5s or 250ms, %s given',
                var_export($string, return: true),
            ));
        }

        [$numberWithUnit, $number, $unit] = $match;
        $value = (float) $number;

        // More than 308 digits can overflow to INF, which fromFloat() treats as an invalid argument.
        if (is_infinite($value)) {
            throw outOfRange();
        }

        $duration = $duration->add(FloatConversion::fromFloat($value, match ($unit) {
            'ns' => 1,
            'us', "\u{B5}s", "\u{3BC}s" => NANOSECONDS_PER_MICROSECOND,
            'ms' => NANOSECONDS_PER_MILLISECOND,
            's' => NANOSECONDS_PER_SECOND,
            'm' => SECONDS_PER_MINUTE * NANOSECONDS_PER_SECOND,
            'h' => SECONDS_PER_HOUR * NANOSECONDS_PER_SECOND,
        }));
        $offset += \strlen($numberWithUnit);
    } while ($offset < $length);

    return $negative ? $duration->negate() : $duration;
}

/**
 * The elapsed time from $from to $to, negative if $to is earlier. Computed from the timestamps,
 * so a change of the UTC offset (DST) between them does not count.
 *
 * @api
 * @throws TimeException if the resulting duration is outside the range of `Time\Duration`
 */
function durationBetween(\DateTimeInterface $from, \DateTimeInterface $to): Duration
{
    // A float on 32-bit PHP beyond int, in the range or not: fromParts() takes either.
    $seconds = timestamp($to) - timestamp($from);
    $microseconds = (int) $to->format('u') - (int) $from->format('u');

    // The parts take the sign of the whole: -1.25 seconds are -1 second and -250_000 microseconds.
    if ($seconds > 0 && $microseconds < 0) {
        --$seconds;
        $microseconds += MICROSECONDS_PER_SECOND;
    } elseif ($seconds < 0 && $microseconds > 0) {
        ++$seconds;
        $microseconds -= MICROSECONDS_PER_SECOND;
    }

    return fromParts($seconds, $microseconds * NANOSECONDS_PER_MICROSECOND);
}

/**
 * $time moved by the duration, back if it is negative, whatever the UTC offset (DST) does in between.
 * The nanoseconds below a microsecond are dropped: DateTimeImmutable cannot hold them.
 * Beyond the int64 timestamps (the year ±292 billion) the result is a wrong time or an error:
 * DateTimeImmutable::add() wraps around there too.
 *
 * @api
 */
function shiftTime(\DateTimeImmutable $time, Duration $duration): \DateTimeImmutable
{
    $sign = $duration->negative ? -1 : 1;
    // A float on 32-bit PHP beyond int: DateTimeImmutable takes timestamps of int64.
    $seconds = timestamp($time) + $sign * $duration->seconds;
    $microseconds = (int) $time->format('u') + $sign * intdiv($duration->nanoseconds, NANOSECONDS_PER_MICROSECOND);

    if ($microseconds < 0) {
        --$seconds;
        $microseconds += MICROSECONDS_PER_SECOND;
    } elseif ($microseconds >= MICROSECONDS_PER_SECOND) {
        ++$seconds;
        $microseconds -= MICROSECONDS_PER_SECOND;
    }

    // Not setMicrosecond(), which is of PHP 8.4. modify() keeps the class of $time, but '@' sets UTC,
    // and the sign is of the whole number: '@-0.250000' is a quarter of a second before 1970.
    if ($seconds < 0 && $microseconds > 0) {
        $timestamp = \sprintf('@-%s.%06d', whole(-($seconds + 1)), MICROSECONDS_PER_SECOND - $microseconds);
    } else {
        $timestamp = \sprintf('@%s.%06d', whole($seconds), $microseconds);
    }

    return $time->modify($timestamp)->setTimezone($time->getTimezone());
}

/**
 * $time rounded to a multiple of the unit since 1970-01-01 00:00:00 UTC:
 * roundTimeTo($now, minutes(5), RoundingMode::NegativeInfinity) is the start of a window of 5 minutes.
 * The function uses elapsed time in every time zone. With hours(24), it rounds to UTC midnight.
 * Time.Round() and Time.Truncate() of Go count from the year 1: the same result for a unit that divides a day,
 * but a week starts on Thursday here and on Monday there.
 * Within 512 seconds of the ends of int64 timestamps (the year ±292 billion) the result may not be a multiple.
 *
 * @api
 * @param Duration $unit positive, of whole microseconds: DateTimeImmutable cannot hold less
 * @throws \ValueError if the unit is not positive or has a fraction of a microsecond
 */
function roundTimeTo(\DateTimeImmutable $time, Duration $unit, \RoundingMode $rounding): \DateTimeImmutable
{
    if ($unit->nanoseconds % NANOSECONDS_PER_MICROSECOND !== 0) {
        throw new \ValueError(\sprintf(
            'A unit of rounding a time must be whole microseconds, %s given',
            formatDuration($unit),
        ));
    }

    // A float on 32-bit PHP beyond int.
    $seconds = timestamp($time);
    $microseconds = (int) $time->format('u');
    $negative = $seconds < 0;

    // The magnitude: a quarter of a second before 1970 is the second -1 and 750_000 microseconds.
    if ($negative && $microseconds > 0) {
        $seconds = -($seconds + 1);
        $microseconds = MICROSECONDS_PER_SECOND - $microseconds;
    } elseif ($negative) {
        $seconds = -$seconds;
    }

    $step = Rounding::step($seconds, $microseconds * NANOSECONDS_PER_MICROSECOND, $negative, $unit, $rounding);

    return shiftTime($time, $negative ? $step->negate() : $step);
}

/**
 * Returns the time since an arbitrary origin on the system's monotonic clock.
 *
 * @api
 */
function monotonicTime(): Duration
{
    return Duration::fromSeconds(...hrtime());
}

/**
 * Blocks the current thread for the duration. Zero and negative durations return immediately.
 *
 * @api
 * @throws TimeException if the system cannot complete the sleep
 */
function sleep(Duration $duration): void
{
    while ($duration > ZERO_DURATION) {
        $duration = sleepUntilSignal($duration);
    }
}

/**
 * Blocks the current thread until the duration elapses or a signal interrupts the wait.
 * Returns the remaining duration on interruption, or ZERO_DURATION after completion or for a non-positive duration.
 *
 * @api
 * @throws TimeException if the system cannot complete the sleep
 */
function sleepUntilSignal(Duration $duration): Duration
{
    if ($duration <= ZERO_DURATION) {
        return ZERO_DURATION;
    }

    $remaining = time_nanosleep($duration->seconds, $duration->nanoseconds);

    return match ($remaining) {
        true => ZERO_DURATION,
        false => throw new TimeException('Unable to sleep for the requested duration'),
        default => Duration::fromSeconds(...$remaining),
    };
}
