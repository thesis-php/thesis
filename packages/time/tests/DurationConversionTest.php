<?php

declare(strict_types=1);

namespace Thesis\Time;

use Testo\Assert;
use Testo\Core\Exception\SkipTest;
use Testo\Data\DataProvider;
use Testo\Test;
use Time\Duration;

#[Test]
final class DurationConversionTest
{
    /**
     * @return iterable<string, array{\Closure(): mixed, string}>
     */
    public static function calls(): iterable
    {
        yield 'toNs' => [static fn() => toNs(sec(1.5)), '1500000000'];
        yield 'toUs' => [static fn() => toUs(ns(1999), \RoundingMode::TowardsZero), '1'];
        yield 'toMs' => [static fn() => toMs(us(1999), \RoundingMode::TowardsZero), '1'];
        yield 'toMs rounded up' => [static fn() => toMs(us(1001), \RoundingMode::PositiveInfinity), '2'];
        yield 'toSec' => [static fn() => toSec(ms(-1999), \RoundingMode::TowardsZero), '-1'];
        yield 'toSec rounded down' => [static fn() => toSec(ms(-1001), \RoundingMode::NegativeInfinity), '-2'];
        yield 'toSec of a half to even' => [static fn() => toSec(ms(2500), \RoundingMode::HalfEven), '2'];
        yield 'toMinutes' => [static fn() => toMinutes(sec(119), \RoundingMode::TowardsZero), '1'];
        yield 'toMinutes of a half to even' => [static fn() => toMinutes(sec(-90), \RoundingMode::HalfEven), '-2'];
        yield 'toMinutes above a half' => [
            static fn() => toMinutes(Duration::fromSeconds(30, 1), \RoundingMode::HalfTowardsZero),
            '1',
        ];
        yield 'toHours' => [static fn() => toHours(minutes(-119), \RoundingMode::TowardsZero), '-1'];
        yield 'toHours of a half' => [static fn() => toHours(minutes(30), \RoundingMode::HalfOdd), '1'];
        yield 'toNsFloat' => [static fn() => toNsFloat(sec(1.5)), '1500000000.0'];
        yield 'negative toNsFloat' => [static fn() => toNsFloat(ns(-1)), '-1.0'];
        // Above 2^53 ns a float is a multiple of 2: the nearest one.
        yield 'toNsFloat above 2^53 ns' => [
            static fn() => toNsFloat(Duration::fromSeconds(10_000_000, 500_000_003)),
            '10000000500000004.0',
        ];
        yield 'toUsFloat' => [static fn() => toUsFloat(ns(1500)), '1.5'];
        yield 'negative toUsFloat' => [static fn() => toUsFloat(sec(-1)->sub(ns(1))), '-1000000.001'];
        yield 'toMsFloat' => [static fn() => toMsFloat(us(1500)), '1.5'];
        yield 'negative toMsFloat' => [static fn() => toMsFloat(ns(-1)), '-1.0E-6'];
        // At 2^53 + 1 ns, converting the total to a float first loses the last nanosecond.
        yield 'toMsFloat just above 2^53 ns' => [
            static fn() => toMsFloat(Duration::fromSeconds(9_007_199, 254_740_993)),
            '9007199254.740993',
        ];
        yield 'toSecFloat' => [static fn() => toSecFloat(ms(1500)), '1.5'];
        yield 'negative toSecFloat' => [static fn() => toSecFloat(ns(-1)), '-1.0E-9'];
        yield 'toSecFloat rounds once' => [static fn() => toSecFloat(sec(1.118)), '1.118'];
        // Above 2^53 nanoseconds the whole units stay exact.
        yield 'toSecFloat above 2^53 ns' => [
            static fn() => toSecFloat(Duration::fromSeconds(10_000_000, 500_000_001)),
            '10000000.500000002',
        ];
        yield 'toMinutesFloat' => [static fn() => toMinutesFloat(sec(90)), '1.5'];
        yield 'negative toMinutesFloat' => [static fn() => toMinutesFloat(sec(-90)), '-1.5'];
        // A float of seconds divided by 60 rounds twice: 0.009000000000000001 and 0.020999999999999998.
        yield 'toMinutesFloat rounds once' => [static fn() => toMinutesFloat(minutes(0.009)), '0.009'];
        yield 'toHoursFloat' => [static fn() => toHoursFloat(minutes(90)), '1.5'];
        yield 'negative toHoursFloat' => [static fn() => toHoursFloat(minutes(-90)), '-1.5'];
        yield 'toHoursFloat rounds once' => [static fn() => toHoursFloat(hours(0.021)), '0.021'];
        // Splitting off whole hours here rounds twice and gives 1250.9998964921738.
        yield 'toHoursFloat just above 2^52 ns' => [
            static fn() => toHoursFloat(Duration::fromSeconds(4_503_599, 627_371_826)),
            '1250.999896492174',
        ];
        yield 'toHoursFloat above 2^53 ns' => [static fn() => toHoursFloat(minutes(200_000.5)), '3333.3416666666667'];

        yield from \PHP_INT_SIZE === 4 ? self::callsOf32Bits() : self::callsOf64Bits();
    }

    /**
     * @return iterable<string, array{\Closure(): mixed, string}>
     */
    public static function callsOf32Bits(): iterable
    {
        yield 'toNs of max int' => [static fn() => toNs(ns(PHP_INT_MAX)), '2147483647'];
        yield 'toNs above max int' => [static fn() => toNs(ns(PHP_INT_MAX)->add(ns(1))), NOT_INT];
        // PHP_INT_MIN would fit, but the magnitude is rounded first.
        yield 'toNs of min int' => [static fn() => toNs(ns(PHP_INT_MIN)), NOT_INT];
        yield 'toNs of max int below zero' => [static fn() => toNs(ns(-PHP_INT_MAX)), '-2147483647'];
        yield 'toUs to max int' => [
            static fn() => toUs(Duration::fromSeconds(2147, 483_647_999), \RoundingMode::TowardsZero),
            '2147483647',
        ];
        yield 'toUs rounded above max int' => [
            static fn() => toUs(Duration::fromSeconds(2147, 483_647_001), \RoundingMode::PositiveInfinity),
            NOT_INT,
        ];
        yield 'toMs to max int' => [static fn() => toMs(sec(2_147_483), \RoundingMode::TowardsZero), '2147483000'];
        yield 'toMs above max int' => [static fn() => toMs(sec(2_147_484), \RoundingMode::TowardsZero), NOT_INT];
        yield 'toSec of max' => [
            static fn() => toSec(Duration::fromSeconds(PHP_INT_MAX, 999_999_999), \RoundingMode::TowardsZero),
            '2147483647',
        ];
        yield 'toSec of max rounded up' => [
            static fn() => toSec(Duration::fromSeconds(PHP_INT_MAX, 1), \RoundingMode::AwayFromZero),
            NOT_INT,
        ];
        yield 'toHours of max' => [static fn() => toHours(sec(PHP_INT_MAX), \RoundingMode::TowardsZero), '596523'];
        // The float conversions never throw: the products wider than int are floats.
        yield 'toNsFloat above max int' => [static fn() => toNsFloat(sec(3)), '3000000000.0'];
        yield 'toNsFloat of max' => [
            static fn() => toNsFloat(Duration::fromSeconds(PHP_INT_MAX, 999_999_999)),
            '2.147483648E+18',
        ];
        yield 'toUsFloat of max' => [
            static fn() => toUsFloat(Duration::fromSeconds(PHP_INT_MAX, 999_999_999)),
            '2147483648000000.0',
        ];
        yield 'toMsFloat above max int' => [static fn() => toMsFloat(sec(2_147_484)), '2147484000.0'];
        yield 'toMinutesFloat of max' => [
            static fn() => toMinutesFloat(Duration::fromSeconds(PHP_INT_MAX, 999_999_999)),
            '35791394.13333333',
        ];
    }

    /**
     * @return iterable<string, array{\Closure(): mixed, string}>
     */
    public static function callsOf64Bits(): iterable
    {
        yield 'toNs of max' => [
            static fn() => toNs(Duration::fromSeconds(9_223_372_035, 999_999_999)),
            '9223372035999999999',
        ];
        yield 'toNs of min' => [
            static fn() => toNs(Duration::fromSeconds(9_223_372_035, 999_999_999)->negate()),
            '-9223372035999999999',
        ];
        yield 'toSec of max rounded up' => [
            static fn() => toSec(Duration::fromSeconds(9_223_372_035, 1), \RoundingMode::AwayFromZero),
            '9223372036',
        ];
    }

    /**
     * @param \Closure(): mixed $call
     */
    #[DataProvider('calls')]
    public function returns(\Closure $call, string $expected): void
    {
        Assert::same(outcome($call), $expected);
    }

    public function roundsAsRoundOfFloats(): void
    {
        // @phpstan-ignore smaller.alwaysFalse (PHPStan takes the PHP of the monorepo, the package runs on 8.2)
        if (\PHP_VERSION_ID < 80400) {
            throw new SkipTest('round() takes a \RoundingMode since PHP 8.4.');
        }

        foreach (\RoundingMode::cases() as $rounding) {
            for ($thousandths = -3500; $thousandths <= 3500; $thousandths += 250) {
                $expected = (int) round($thousandths / 1000, mode: $rounding);
                $message = "{$thousandths} / 1000, {$rounding->name}";

                Assert::same(toUs(ns($thousandths), $rounding), $expected, $message);
                Assert::same(toSec(ms($thousandths), $rounding), $expected, $message);
                Assert::same(toMinutes(ms($thousandths * 60), $rounding), $expected, $message);
            }
        }
    }
}
