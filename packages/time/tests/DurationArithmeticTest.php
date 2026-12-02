<?php

declare(strict_types=1);

namespace Thesis\Time;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
final class DurationArithmeticTest
{
    /**
     * @return iterable<string, array{\Closure(): mixed, string}>
     */
    public static function calls(): iterable
    {
        yield 'multiply' => [static fn() => multiply(ms(1500), 3), '4.500000000'];
        yield 'multiply by negative' => [static fn() => multiply(ms(1500), -2), '-3.000000000'];
        yield 'multiply negative by negative' => [static fn() => multiply(ms(-1500), -2), '3.000000000'];
        yield 'multiply by float' => [static fn() => multiply(sec(1), 1.5), '1.500000000'];
        yield 'multiply by float rounds' => [static fn() => multiply(ns(3), 0.5), '0.000000002'];
        yield 'multiply by negative float' => [static fn() => multiply(sec(2), -0.25), '-0.500000000'];
        yield 'multiply zero by min int' => [static fn() => multiply(ZERO_DURATION, PHP_INT_MIN), '0.000000000'];
        yield 'multiply above max' => [static fn() => multiply(hours(500_000), 2000), OUT_OF_RANGE];
        yield 'multiply long by float' => [static fn() => multiply(sec(2_000_000_000), -1.0), '-2000000000.000000000'];
        // The product of a finite factor may overflow to INF: the result is out of range, the factor is not wrong.
        yield 'multiply by max float' => [static fn() => multiply(sec(2), PHP_FLOAT_MAX), OUT_OF_RANGE];
        yield 'multiply by min float' => [static fn() => multiply(sec(2), -PHP_FLOAT_MAX), OUT_OF_RANGE];
        yield 'multiply by NAN' => [
            static fn() => multiply(sec(1), NAN),
            'ValueError: A duration must be finite, NAN given',
        ];
        // Not NAN, the product of zero and INF.
        yield 'multiply zero by INF' => [
            static fn() => multiply(ZERO_DURATION, INF),
            'ValueError: A duration must be finite, INF given',
        ];
        yield 'ratio' => [static fn() => ratio(sec(30), minutes(2)), '0.25'];
        yield 'ratio above one' => [static fn() => ratio(sec(5), ms(2000)), '2.5'];
        yield 'ratio of nanoseconds' => [static fn() => ratio(ns(1), ns(3)), '0.3333333333333333'];
        yield 'ratio of negative' => [static fn() => ratio(ms(-1500), sec(1)), '-1.5'];
        yield 'ratio to negative' => [static fn() => ratio(ms(1500), sec(-1)), '-1.5'];
        yield 'ratio of negative to negative' => [static fn() => ratio(sec(-1), sec(-4)), '0.25'];
        yield 'ratio of zero' => [static fn() => ratio(ZERO_DURATION, sec(1)), '0.0'];
        // As the division of PHP gives it.
        yield 'ratio of zero to negative' => [static fn() => ratio(ZERO_DURATION, sec(-1)), '-0.0'];
        yield 'ratio to zero' => [static fn() => ratio(sec(1), ZERO_DURATION), 'DivisionByZeroError: Division by zero'];
        yield 'ratio of zero to zero' => [
            static fn() => ratio(ZERO_DURATION, ZERO_DURATION),
            'DivisionByZeroError: Division by zero',
        ];
        // The float seconds are rounded already: 0.3 / 0.1 is 2.9999999999999996, and its floor loses an interval.
        yield 'ratio rounds once' => [static fn() => ratio(sec(0.3), sec(0.1)), '3.0'];
        yield 'ratio above 2^53 ns' => [static fn() => ratio(hours(24 * 365), hours(24)), '365.0'];
        yield 'ratio of long to short' => [static fn() => ratio(sec(2_000_000_000), ns(1)), '2.0E+18'];
        yield 'ratio of short to long' => [static fn() => ratio(ns(1), sec(2_000_000_000)), '5.0E-19'];

        yield from \PHP_INT_SIZE === 4 ? self::callsOf32Bits() : self::callsOf64Bits();
    }

    /**
     * @return iterable<string, array{\Closure(): mixed, string}>
     */
    public static function callsOf32Bits(): iterable
    {
        yield 'multiply by min int' => [static fn() => multiply(ns(1), PHP_INT_MIN), '-2.147483648'];
        yield 'multiply max by 2' => [static fn() => multiply(sec(PHP_INT_MAX), 2), OUT_OF_RANGE];
    }

    /**
     * @return iterable<string, array{\Closure(): mixed, string}>
     */
    public static function callsOf64Bits(): iterable
    {
        yield 'multiply by min int' => [static fn() => multiply(ns(1), PHP_INT_MIN), OUT_OF_RANGE];
    }

    /**
     * @param \Closure(): mixed $call
     */
    #[DataProvider('calls')]
    public function returns(\Closure $call, string $expected): void
    {
        Assert::same(outcome($call), $expected);
    }

    public function recognizesZero(): void
    {
        Assert::true(isZero(ZERO_DURATION));
        Assert::false(isZero(ns(1)));
        Assert::false(isZero(ns(-1)));
    }
}
