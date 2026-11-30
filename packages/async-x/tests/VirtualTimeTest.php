<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO;

#[Test]
final class VirtualTimeTest
{
    public function deadlinesAndNestedRunsHaveIndependentClocks(): void
    {
        $elapsed = virtualTime(static function () {
            try {
                timeout(sec(3600), static fn() => delay(sec(7200)));
                Assert::fail('Expected the virtual deadline to expire.');
            } catch (TimedOut) {
                Assert::equals(now(), sec(3600));
            }

            try {
                virtualTime(static function () {
                    Assert::equals(now(), ZERO);
                    delay(sec(10));

                    throw new \DomainException();
                });
            } catch (\DomainException) {
                delay(sec(1));
            }

            return now();
        });

        Assert::equals($elapsed, sec(3601));
    }

    public function cancellingAnOuterTaskWakesItOnItsOwnClock(): void
    {
        virtualTime(static fn() => async(static function (Group $group) {
            $cleanup = null;
            $task = $group->task(static function () use (&$cleanup) {
                try {
                    delay(sec(100));
                } finally {
                    $cleanup = now();
                }
            });
            delay(sec(1));

            virtualTime(static function () use ($task, &$cleanup) {
                $task->cancel();
                delay(sec(5));
                Assert::same($cleanup, null);
            });

            checkpoint();
            Assert::equals($cleanup, sec(1));
        }));
    }

    public function tasksWithZeroDelaysBothMakeProgress(): void
    {
        virtualTime(static fn() => async(static function (Group $group) {
            $steps = [0, 0];

            foreach ([0, 1] as $task) {
                $group->task(static function () use (&$steps, $task) {
                    for ($i = 0; $i < 3; ++$i) {
                        delay(ZERO);
                        ++$steps[$task];
                    }

                    Assert::true($steps[1 - $task] > 0);
                });
            }
        }), seed: 42);
    }

    public function theSeedReplaysTheOrderOfReadyWaits(): void
    {
        $run = static fn(?int $seed) => virtualTime(static function () {
            $order = [];
            async(static function (Group $group) use (&$order) {
                foreach (range(1, 8) as $number) {
                    $group->task(static function () use (&$order, $number) {
                        checkpoint();
                        $order[] = $number;
                    });
                }
            });

            return $order;
        }, $seed);

        Assert::same($run(null), range(1, 8));
        Assert::same($run(42), $run(42));
        Assert::true($run(42) !== $run(43));
    }
}
