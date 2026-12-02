<?php

declare(strict_types=1);

namespace Thesis\Time;

use Testo\Assert;
use Testo\Core\Exception\SkipTest;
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

    public function signalInterruptsSleepUntilSignalAndSleepResumes(): void
    {
        if (!\extension_loaded('pcntl')) {
            throw new SkipTest('Signal handling requires ext-pcntl, which the official 32-bit PHP image omits.');
        }

        $previous = pcntl_signal_get_handler(SIGALRM);
        $async = pcntl_async_signals(true);
        $signals = 0;

        try {
            pcntl_signal(SIGALRM, static function () use (&$signals) {
                ++$signals;
            });

            $delay = ms(1500);
            pcntl_alarm(1);
            $remaining = sleepUntilSignal($delay);
            Assert::same($signals, 1);
            Assert::true($remaining > ZERO_DURATION && $remaining < $delay);

            $watch = Stopwatch::start();
            pcntl_alarm(1);
            sleep($delay);
            Assert::same($signals, 2);
            Assert::true($watch->elapsed() >= $delay);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $previous);
            pcntl_async_signals($async);
        }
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
