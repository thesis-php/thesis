<?php

declare(strict_types=1);

namespace Thesis\Time\Internal;

use Time\Duration;
use Time\TimeException;
use function Thesis\Time\formatDuration;
use function Thesis\Time\isZero;

/**
 * @internal
 */
final class Rounding
{
    /**
     * A quotient truncated toward zero, rounded by how its remainder compares with a half, then signed.
     *
     * @param int|float $quotient a float is an int that overflowed in the arithmetic of the caller
     * @param ?int $half how the remainder compares with a half of the divisor, null if nothing remains
     * @throws TimeException if the result does not fit in int
     */
    public static function roundQuotient(int|float $quotient, ?int $half, bool $negative, \RoundingMode $rounding): int
    {
        if (\is_float($quotient)) {
            throw self::notInt();
        }

        $awayFromZero = self::isRoundedAwayFromZero(
            half: $half,
            isOdd: $quotient % 2 !== 0,
            negative: $negative,
            rounding: $rounding,
        );

        if ($awayFromZero && $quotient === PHP_INT_MAX) {
            throw self::notInt();
        }

        $magnitude = $awayFromZero ? $quotient + 1 : $quotient;

        return $negative ? -$magnitude : $magnitude;
    }

    /**
     * What to add to a magnitude to round it to a multiple of the unit: the rest of the unit away from zero
     * or the remainder, negated, toward it. The magnitude is in parts: a timestamp is beyond the range of Duration.
     *
     * @param int|float $seconds not negative, a float beyond int: a whole number, exact below 2^53
     * @param int $nanoseconds not negative, less than a second
     * @param bool $negative whether the magnitude is of a negative value
     * @throws \ValueError if the unit is not positive
     */
    public static function step(
        int|float $seconds,
        int $nanoseconds,
        bool $negative,
        Duration $unit,
        \RoundingMode $rounding,
    ): Duration {
        if ($unit->negative || isZero($unit)) {
            throw new \ValueError(\sprintf('A unit of rounding must be positive, %s given', formatDuration($unit)));
        }

        // Neither the quotient nor the nanoseconds fit in int on 32-bit PHP and for a timestamp, hence no division:
        // the unit is doubled up to the magnitude, then the multiples are taken from it, the largest first.
        $multiples = [];

        for (
            $multiple = [$unit->seconds, $unit->nanoseconds];
            $multiple <= [$seconds, $nanoseconds];
            $multiple = self::doubled($multiple)
        ) {
            $multiples[] = $multiple;
        }

        $isOdd = false;

        foreach (array_reverse($multiples) as $multiple) {
            // The last multiple is the unit itself: the quotient is odd if it is taken.
            $isOdd = $multiple <= [$seconds, $nanoseconds];

            if ($isOdd) {
                $seconds -= $multiple[0];
                $nanoseconds -= $multiple[1];

                if ($nanoseconds < 0) {
                    --$seconds;
                    $nanoseconds += NANOSECONDS_PER_SECOND;
                }
            }
        }

        // Below the unit, so the seconds are an int again.
        $remainder = Duration::fromSeconds((int) $seconds, $nanoseconds);
        $restOfUnit = $unit->sub($remainder);
        $half = isZero($remainder) ? null : $remainder <=> $restOfUnit;

        return self::isRoundedAwayFromZero($half, $isOdd, $negative, $rounding) ? $restOfUnit : $remainder->negate();
    }

    /**
     * Whether a quotient truncated toward zero goes a unit further from it.
     *
     * @param ?int $half how the remainder compares with a half of the divisor, null if nothing remains
     * @param bool $isOdd whether the truncated quotient is odd
     */
    private static function isRoundedAwayFromZero(
        ?int $half,
        bool $isOdd,
        bool $negative,
        \RoundingMode $rounding,
    ): bool {
        return $half !== null && match ($rounding) {
            \RoundingMode::TowardsZero => false,
            \RoundingMode::AwayFromZero => true,
            \RoundingMode::PositiveInfinity => !$negative,
            \RoundingMode::NegativeInfinity => $negative,
            \RoundingMode::HalfAwayFromZero => $half >= 0,
            \RoundingMode::HalfTowardsZero => $half > 0,
            \RoundingMode::HalfEven => $half > 0 || ($half === 0 && $isOdd),
            \RoundingMode::HalfOdd => $half > 0 || ($half === 0 && !$isOdd),
        };
    }

    /**
     * @param array{int|float, int} $magnitude seconds and nanoseconds
     * @return array{int|float, int}
     */
    private static function doubled(array $magnitude): array
    {
        [$seconds, $nanoseconds] = $magnitude;
        // Less than 2 billion: fits in int on 32-bit PHP too.
        $nanoseconds *= 2;

        // Keeping a whole second in the nanosecond part gives the same remainder after borrowing.
        // @infection-ignore LessThan
        return $nanoseconds < NANOSECONDS_PER_SECOND
            ? [$seconds * 2, $nanoseconds]
            : [$seconds * 2 + 1, $nanoseconds - NANOSECONDS_PER_SECOND];
    }

    /**
     * Only on 32-bit PHP: on 64-bit PHP every duration fits in int nanoseconds.
     */
    private static function notInt(): TimeException
    {
        return new TimeException('The duration in this unit does not fit in int');
    }
}
