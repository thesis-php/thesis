<?php

declare(strict_types=1);

namespace Thesis\Time;

use Random\Engine\Mt19937;
use Random\Randomizer;
use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;
use Time\Duration;
use const Thesis\Time\Internal\MAX_SECONDS;

#[Test]
final class DurationStringTest
{
    /**
     * @return iterable<string, array{string, Duration, string}>
     */
    public static function decimalNanoseconds(): iterable
    {
        yield 'signed zero' => ['-000', ZERO_DURATION, '0'];
        yield 'negative fraction' => ['-00042', ns(-42), '-42'];
        yield 'whole second' => ['1000000000', sec(1), '1000000000'];
        yield 'above 2^53' => ['+09007199254740993', signed(9_007_199, 254_740_993), '9007199254740993'];

        $maximum = \PHP_INT_SIZE === 4 ? '2147483647999999999' : '9223372035999999999';
        $duration = Duration::fromSeconds(MAX_SECONDS, 999_999_999);
        yield 'maximum' => [$maximum, $duration, $maximum];
        yield 'minimum' => ['-' . $maximum, $duration->negate(), '-' . $maximum];
    }

    #[DataProvider('decimalNanoseconds')]
    public function convertsDecimalNanoseconds(string $input, Duration $duration, string $expected): void
    {
        Assert::equals(fromNsString($input), $duration);
        Assert::same(toNsString($duration), $expected);
    }

    public function rejectsNanosecondsOutsideTheRange(): void
    {
        $overflow = \PHP_INT_SIZE === 4 ? '2147483648000000000' : '9223372036000000000';

        foreach ([$overflow, '-' . $overflow, str_repeat('9', 100)] as $input) {
            Assert::same(outcome(static fn() => fromNsString($input)), OUT_OF_RANGE);
        }
    }

    public function rejectsInvalidDecimalNanoseconds(): void
    {
        foreach (['', '+', '-', '++1', ' 1', "1\n", '1.0', '1e2', '1ns', '١'] as $input) {
            $result = outcome(static fn() => fromNsString($input));
            Assert::same($result, 'Time\TimeException: Expected decimal nanoseconds');
        }
    }

    /**
     * @return iterable<string, array{Duration, string}>
     */
    public static function formats(): iterable
    {
        yield '0s' => [ZERO_DURATION, '0s'];
        yield '15ns' => [ns(15), '15ns'];
        yield '1µs' => [us(1), '1µs'];
        yield '1.5µs' => [ns(1500), '1.5µs'];
        yield '2.5ms' => [us(2500), '2.5ms'];
        yield '999.999999ms' => [ns(999_999_999), '999.999999ms'];
        yield '1s' => [sec(1), '1s'];
        yield '1.5s' => [ms(1500), '1.5s'];
        yield '1.000000001s' => [ns(1_000_000_001), '1.000000001s'];
        yield '1m0s' => [minutes(1), '1m0s'];
        yield '1m30s' => [sec(90), '1m30s'];
        yield '1h0m0s' => [hours(1), '1h0m0s'];
        yield '1h2m3.5s' => [duration(hours: 1, minutes: 2, sec: 3.5), '1h2m3.5s'];
        yield '25h0m0s' => [hours(25), '25h0m0s'];
        yield '-1.5s' => [ms(-1500), '-1.5s'];
        yield '-15ns' => [ns(-15), '-15ns'];
        yield 'max' => \PHP_INT_SIZE === 4
            ? [Duration::fromSeconds(PHP_INT_MAX, 999_999_999), '596523h14m7.999999999s']
            : [Duration::fromSeconds(9_223_372_035, 999_999_999), '2562047h47m15.999999999s'];
    }

    #[DataProvider('formats')]
    public function formatsLikeGo(Duration $duration, string $expected): void
    {
        Assert::same(formatDuration($duration), $expected);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function strings(): iterable
    {
        yield 'zero without a unit' => ['0', '0.000000000'];
        yield 'zero with a plus' => ['+0', '0.000000000'];
        yield 'zero with a minus' => ['-0', '0.000000000'];
        yield 'negative zero' => ['-0s', '0.000000000'];
        yield 'ns' => ['15ns', '0.000000015'];
        yield 'us' => ['1us', '0.000001000'];
        yield 'us with the micro sign' => ["1\u{B5}s", '0.000001000'];
        yield 'us with the Greek mu' => ["1\u{3BC}s", '0.000001000'];
        yield 'ms' => ['2.5ms', '0.002500000'];
        yield 'sec' => ['1.5s', '1.500000000'];
        yield 'minutes' => ['1m30s', '90.000000000'];
        yield 'hours' => ['1h2m3.5s', '3723.500000000'];
        yield 'negative' => ['-1.5s', '-1.500000000'];
        yield 'negative of several units' => ['-1m30s', '-90.000000000'];
        yield 'plus' => ['+5s', '5.000000000'];
        yield 'no digits before the point' => ['.5s', '0.500000000'];
        yield 'no digits after the point' => ['5.s', '5.000000000'];
        yield 'leading zeros' => ['007s', '7.000000000'];
        yield 'a fraction of hours' => ['1.5h', '5400.000000000'];
        yield 'a fraction of minutes' => ['0.1m', '6.000000000'];
        yield 'a fraction of minutes with a carry' => ['0.75m', '45.000000000'];
        yield 'a nanosecond after a second' => ['1.000000001s', '1.000000001'];
        yield 'units in any order' => ['1s1h', '3601.000000000'];
        yield 'a unit twice' => ['1s1.5s', '2.500000000'];
        // Each number is rounded to nanoseconds: a float of 0.1 + 0.2 is 0.30000000000000004.
        yield 'tenths' => ['0.1s0.2s', '0.300000000'];
        yield 'below a half of ns' => ['0.4ns', '0.000000000'];
        yield 'a half of ns' => ['0.5ns', '0.000000001'];
        yield 'a negative half of ns' => ['-0.5ns', '-0.000000001'];
        yield 'above a half of ns rounds to a second' => ['1.9999999996s', '2.000000000'];
        yield '3.6 ns in hours' => ['0.000000000001h', '0.000000004'];
        yield '0.6 ns in minutes' => ['0.00000000001m', '0.000000001'];
        yield '0.48 ns in minutes' => ['0.000000000008m', '0.000000000'];
        yield 'more digits than a float holds' => ['0.33333333333333333333s', '0.333333333'];
        yield 'hours above any int' => ['999999999999999999999999999999h', OUT_OF_RANGE];
        yield 'zeros above any int' => ['000000000000000000000000000001h', '3600.000000000'];
        yield 'ns above any float' => [str_repeat('9', 400) . 'ns', OUT_OF_RANGE];

        foreach ([
            '', '-', '+', '1', '1.5', '00', '0.0', 's', '.s', '-.s', '1x', '1 s', ' 1s', '1s ', "1s\n", "1s\0", '1S',
            '1d', '1w', '--1s', '1s-1s', '1s+1s', '1e3s', '1,5s', '1h30', '1ms1', '1.2.3s', "1\u{B5}", 'PT1S',
        ] as $string) {
            yield var_export($string, true) => [
                $string,
                \sprintf(
                    'Time\TimeException: A duration must be like 1h30m, 1.5s or 250ms, %s given',
                    var_export($string, true),
                ),
            ];
        }

        yield from \PHP_INT_SIZE === 4 ? self::stringsOf32Bits() : self::stringsOf64Bits();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function stringsOf64Bits(): iterable
    {
        yield 'max' => ['2562047h47m15.999999999s', '9223372035.999999999'];
        yield 'min' => ['-2562047h47m15.999999999s', '-9223372035.999999999'];
        yield 'a fraction of hours near max' => ['2562047.5h', '9223371000.000000000'];
        yield 'sec above max' => ['9223372036s', OUT_OF_RANGE];
        yield 'a sum above max' => ['9223372035s1s', OUT_OF_RANGE];
        yield 'a sum below min' => ['-9223372035s1s', OUT_OF_RANGE];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function stringsOf32Bits(): iterable
    {
        yield 'max' => ['596523h14m7.999999999s', '2147483647.999999999'];
        yield 'min' => ['-596523h14m7.999999999s', '-2147483647.999999999'];
        yield 'ns above max int' => ['3000000000ns', '3.000000000'];
        yield 'sec above max' => ['2147483648s', OUT_OF_RANGE];
        yield 'a sum above max' => ['2147483647s1s', OUT_OF_RANGE];
        yield 'a sum below min' => ['-2147483647s1s', OUT_OF_RANGE];
    }

    #[DataProvider('strings')]
    public function parsesLikeGo(string $string, string $expected): void
    {
        Assert::same(outcome(static fn() => parseDuration($string)), $expected);
    }

    public function parsesWhatFormatWrites(): void
    {
        $random = new Randomizer(new Mt19937(1));

        for ($case = 0; $case < 2000; ++$case) {
            // Of every length, a half without seconds: formatDuration() changes the unit below a second,
            // a millisecond and a microsecond.
            $duration = signed(
                seconds: $random->getInt(0, 1) * $random->getInt(0, intdiv(MAX_SECONDS, 10 ** $random->getInt(0, 9))),
                nanoseconds: $random->getInt(0, 10 ** $random->getInt(0, 9) - 1),
                negative: $random->getInt(0, 1) === 1,
            );
            $string = formatDuration($duration);

            Assert::same(describe(parseDuration($string)), describe($duration), $string);
        }
    }
}
