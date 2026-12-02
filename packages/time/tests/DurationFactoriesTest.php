<?php

declare(strict_types=1);

namespace Thesis\Time;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;
use Time\Duration;

#[Test]
final class DurationFactoriesTest
{
    /**
     * @return iterable<string, array{\Closure(): mixed, string}>
     */
    public static function calls(): iterable
    {
        yield 'zero duration default' => [static fn(Duration $delay = ZERO_DURATION) => $delay, '0.000000000'];
        yield 'ns' => [static fn() => ns(1_500_000_001), '1.500000001'];
        yield 'negative ns' => [static fn() => ns(-1), '-0.000000001'];
        yield 'us' => [static fn() => us(1.5), '0.000001500'];
        yield 'ms' => [static fn() => ms(250), '0.250000000'];
        yield 'negative ms' => [static fn() => ms(-1500), '-1.500000000'];
        yield 'sec' => [static fn() => sec(90), '90.000000000'];
        yield 'float sec' => [static fn() => sec(1.1), '1.100000000'];
        yield 'sec rounds half away from zero' => [static fn() => sec(0.0000000005), '0.000000001'];
        yield 'negative sec rounds half away from zero' => [static fn() => sec(-0.0000000005), '-0.000000001'];
        // round() of PHP 8.3 and older rounds to 15 digits first and leaves a value of 1e15 and above as it is.
        yield 'sec just below a half' => [static fn() => sec(4.9999999999999994e-10), '0.000000000'];
        yield 'sec of 15 digits just below a half' => [static fn() => sec(1.0000000004999998), '1.000000000'];
        yield 'sec above 1e15 ns' => [static fn() => sec(2000000.0000000007), '2000000.000000001'];
        yield 'hours above 1e15 ns' => [static fn() => hours(300.0000000000002), '1080000.000000001'];
        yield 'min int sec' => [static fn() => sec(PHP_INT_MIN), OUT_OF_RANGE];
        yield 'float sec above max' => [static fn() => sec(1e10), OUT_OF_RANGE];
        yield 'float sec at 2^63 ns' => [static fn() => sec(2.0 ** 63 / 1e9), OUT_OF_RANGE];
        yield 'float sec at -2^63 ns' => [static fn() => sec(-2.0 ** 63 / 1e9), OUT_OF_RANGE];
        // The nanoseconds of a finite float may overflow to INF.
        yield 'max float sec' => [static fn() => sec(PHP_FLOAT_MAX), OUT_OF_RANGE];
        yield 'min float ms' => [static fn() => ms(-PHP_FLOAT_MAX), OUT_OF_RANGE];
        yield 'NAN sec' => [static fn() => sec(NAN), 'ValueError: A duration must be finite, NAN given'];
        yield 'INF sec' => [static fn() => sec(INF), 'ValueError: A duration must be finite, INF given'];
        yield 'minutes' => [static fn() => minutes(1.5), '90.000000000'];
        yield 'hours' => [static fn() => hours(0.25), '900.000000000'];
        yield 'int hours' => [static fn() => hours(25), '90000.000000000'];
        yield 'max int hours' => [static fn() => hours(PHP_INT_MAX), OUT_OF_RANGE];
        yield 'min int hours' => [static fn() => hours(PHP_INT_MIN), OUT_OF_RANGE];
        yield 'negative hours' => [static fn() => hours(-2), '-7200.000000000'];
        yield 'duration' => [
            static fn() => duration(hours: 1, minutes: 2, sec: 3, ms: 4, us: 5, ns: 6),
            '3723.004005006',
        ];
        yield 'duration of mixed signs' => [static fn() => duration(minutes: 1, sec: -90), '-30.000000000'];
        yield 'empty duration' => [static fn() => duration(), '0.000000000'];

        if (\PHP_INT_SIZE === 4) {
            yield from self::callsOf32Bits();
        }

        if (\PHP_INT_SIZE === 8) {
            yield from self::callsOf64Bits();
        }
    }

    /**
     * @return iterable<string, array{\Closure(): mixed, string}>
     */
    public static function callsOf32Bits(): iterable
    {
        yield 'min int ns' => [static fn() => ns(PHP_INT_MIN), '-2.147483648'];
        yield 'max int ns' => [static fn() => ns(PHP_INT_MAX), '2.147483647'];
        yield 'max int us' => [static fn() => us(PHP_INT_MAX), '2147.483647000'];
        yield 'max int sec' => [static fn() => sec(PHP_INT_MAX), '2147483647.000000000'];
        yield 'float sec to max' => [static fn() => sec(2_147_483_647.5), '2147483647.500000000'];
        yield 'float sec just above max' => [static fn() => sec(2_147_483_648.0), OUT_OF_RANGE];
        yield 'max int minutes' => [static fn() => minutes(35_791_394), '2147483640.000000000'];
        yield 'minutes above max' => [static fn() => minutes(35_791_395), OUT_OF_RANGE];
    }

    /**
     * @return iterable<string, array{\Closure(): mixed, string}>
     */
    public static function callsOf64Bits(): iterable
    {
        yield 'min int ns' => [static fn() => ns(PHP_INT_MIN), OUT_OF_RANGE];
        yield 'max int ns' => [static fn() => ns(PHP_INT_MAX), OUT_OF_RANGE];
        yield 'max sec' => [static fn() => sec(9_223_372_035), '9223372035.000000000'];
        yield 'sec above max' => [static fn() => sec(9_223_372_036), OUT_OF_RANGE];
        yield 'negative sec below min' => [static fn() => sec(-9_223_372_036), OUT_OF_RANGE];
        yield 'max int sec' => [static fn() => sec(PHP_INT_MAX), OUT_OF_RANGE];
        // The float of nanoseconds: they are exact below 2^53.
        yield 'float sec near max' => [static fn() => sec(9_223_372_035.0), '9223372035.000000512'];
        // Above 2^62 nanoseconds a float is a multiple of 1024, and an odd second is not.
        yield 'float sec of an odd second above 2^62 ns' => [
            static fn() => sec(5_000_000_001.5),
            '5000000001.500000256',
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
}
