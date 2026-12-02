<?php

declare(strict_types=1);

namespace Thesis\Time;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
final class SleepTest
{
    public function sleepWaitsForTheDuration(): void
    {
        sleep(ZERO_DURATION);
        sleep(ns(-1));

        $delay = ms(5);
        $watch = Stopwatch::start();
        sleep($delay);
        Assert::true($watch->elapsed() >= $delay);
    }

    /**
     * @return iterable<string, array{\Closure(): mixed, string}>
     */
    public static function calls(): iterable
    {
        yield 'sleep until signal for zero' => [static fn() => sleepUntilSignal(ZERO_DURATION), '0.000000000'];
        yield 'sleep until signal for a negative duration' => [static fn() => sleepUntilSignal(ns(-1)), '0.000000000'];
        yield 'uninterrupted sleep' => [static fn() => sleepUntilSignal(ms(1)), '0.000000000'];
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
