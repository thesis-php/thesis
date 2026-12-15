<?php

declare(strict_types=1);

namespace Thesis\Async;

use Random\Engine;
use Random\Randomizer;
use Testo\Assert;
use Testo\Test;
use Thesis\Async\Internal\Loop;
use function Thesis\Async\Tests\thrown;
use const Thesis\Async\Internal\LOOP;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class RandomizeScheduleTest
{
    public function interruptedShuffleKeepsEveryReadyItemInOrder(): void
    {
        $error = new \RuntimeException();
        $engine = new readonly class ($error) implements Engine {
            public function __construct(
                private \RuntimeException $error,
            ) {}

            public function generate(): string
            {
                throw $this->error;
            }
        };

        $events = [];

        foreach ([1, 2, 1] as $item) {
            LOOP->queue(static function () use (&$events, $item) {
                $events[] = $item;
            });
        }

        Assert::same(thrown(static fn() => self::shuffleOneTick($engine)), $error);
        Assert::same($events, []);
        checkpoint();
        Assert::same($events, [1, 2, 1]);
    }

    public function signalCallbackDefersWorkUntilTheNextBatch(): void
    {
        $events = [];
        $run = static function () use (&$events) {
            $release = onSignal(SIGUSR1, static function () use (&$events) {
                $events[] = 'signal';
                LOOP->queue(static function () use (&$events) {
                    $events[] = 'deferred';
                });
            });

            try {
                foreach ([1, 2] as $item) {
                    LOOP->queue(static function () use (&$events, $item) {
                        $events[] = $item;
                    });
                }
                posix_kill(posix_getpid(), SIGUSR1);
                checkpoint();
                Assert::same($events[2] ?? null, 'signal');
                Assert::count($events, 3);
                checkpoint();
                Assert::same($events[3] ?? null, 'deferred');
            } finally {
                $release();
            }
        };

        randomizeSchedule($run, seed: 42);
    }

    public function pendingWorkSurvivesEnteringAndLeavingASchedule(): void
    {
        $events = [];
        $failure = new \RuntimeException();
        $record = static function (int $item) use (&$events) {
            $events[] = $item;
        };
        LOOP->queue(static fn() => $record(1));
        $body = static function () use ($record, $failure) {
            LOOP->queue(static fn() => $record(2));
            checkpoint();
            LOOP->queue(static fn() => $record(3));
            LOOP->queue(static fn() => $record(4));

            throw $failure;
        };

        Assert::same(thrown(static fn() => randomizeSchedule($body, seed: 42)), $failure);
        sort($events);
        Assert::same($events, [1, 2]);
        LOOP->queue(static fn() => $record(5));
        checkpoint();
        Assert::same($events, [1, 2, 3, 4, 5]);
    }

    public function rejectingASecondScheduleReleasesTheFirstOnUnwind(): void
    {
        $nested = static fn() => randomizeSchedule(static fn() => 1, seed: 2);
        Assert::instanceOf(thrown(static fn() => randomizeSchedule($nested, seed: 1)), \LogicException::class);
        Assert::same($nested(), 1);
    }

    public function tasksWithZeroDelaysBothMakeProgress(): void
    {
        randomizeSchedule(static fn() => async(static function (Group $group) {
            $steps = [0, 0];

            foreach ([0, 1] as $task) {
                $group->task(static function () use (&$steps, $task) {
                    for ($i = 0; $i < 3; ++$i) {
                        delay(ZERO_DURATION);
                        ++$steps[$task];
                    }

                    Assert::true($steps[1 - $task] > 0);
                });
            }
        }), seed: 42);
    }

    public function anyReadyItemCanRunFirst(): void
    {
        $run = static function (?int $seed) {
            $events = [];
            $batch = static function () use (&$events) {
                async(static function (Group $group) use (&$events) {
                    $group->task(static function () use (&$events) {
                        $events[] = 'start';
                    });
                    LOOP->queue(static function () use (&$events) {
                        $events[] = 'callback';
                    });
                    checkpoint();
                    $events[] = 'wake';
                });
            };

            if ($seed === null) {
                $batch();
            } else {
                randomizeSchedule($batch, $seed);
            }

            return $events;
        };

        Assert::same($run(null), ['start', 'callback', 'wake']);
        $first = [];

        foreach (range(0, 15) as $seed) {
            $events = $run($seed);
            $first[] = $events[0] ?? null;
            sort($events);
            Assert::same($events, ['callback', 'start', 'wake']);
        }

        $first = array_unique($first);
        sort($first);
        Assert::same($first, ['callback', 'start', 'wake']);
    }

    public function theSeedReplaysTheOrderOfReadyWaits(): void
    {
        $batch = static function () {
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
        };
        $run = static fn(int $seed) => randomizeSchedule($batch, $seed);

        Assert::same($batch(), range(1, 8));
        Assert::same($run(42), $run(42));
        Assert::true($run(42) !== $run(43));
    }

    private static function shuffleOneTick(Engine $engine): void
    {
        randomizeSchedule(static function () use ($engine) {
            new \ReflectionProperty(Loop::class, 'randomizer')->setValue(Loop::get(), new Randomizer($engine));
            checkpoint();
        }, seed: 0);
    }
}
