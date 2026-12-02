<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Io\Poll\Event;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\AsyncX\Internal\Loop;
use Thesis\AsyncX\Internal\Loop\SystemClock;
use Thesis\AsyncX\Internal\Suspension;
use function Thesis\AsyncX\Tests\thrown;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class VirtualTimeTest
{
    public function cancellingAnotherLoopsTimerLeavesBothRegistrationsIndependent(): void
    {
        $outer = Loop::get();
        $outerId = $outer->watchTimer(sec(60), static fn() => Assert::fail('Outer timer fired.'));

        try {
            virtualTime(static function () use ($outer, $outerId) {
                $inner = Loop::get();
                $fired = false;
                $innerId = $inner->watchTimer(ZERO_DURATION, static function () use (&$fired) {
                    $fired = true;
                });
                $inner->cancel($outerId);
                $outer->cancel($innerId);
                $inner->tick();
                Assert::true($fired);
            });
        } finally {
            $outer->cancel($outerId);
        }
    }

    public function closedLoopRejectsQueuedWorkAndTimers(): void
    {
        $loop = virtualTime(Loop::get(...));
        $callback = static function () {};

        Assert::instanceOf(thrown(static fn() => $loop->queue($callback)), \LogicException::class);
        Assert::instanceOf(thrown(static fn() => $loop->watchTimer(ZERO_DURATION, $callback)), \LogicException::class);
    }

    public function closingTheLoopMakesALateWakeIneffective(): void
    {
        $suspension = new Suspension();
        $fiber = new \Fiber($suspension->suspend(...));
        virtualTime($fiber->start(...));

        Assert::false($suspension->wake());
    }

    public function burningCpuPassesTheDeadlineBeforeTheLoopRunsItsTimer(): void
    {
        virtualTime(static function () {
            $reachedCheckpoint = false;

            try {
                timeout(sec(1), static function () use (&$reachedCheckpoint) {
                    burnCpu(sec(2));
                    $reachedCheckpoint = true;
                    checkpoint();
                    Assert::fail('Continued past the deadline.');
                });
            } catch (TimedOut) {
                Assert::true($reachedCheckpoint);
                Assert::equals(now(), sec(2));
            }
        });
    }

    public function firstRealTimerWaitsWithoutSpinning(): void
    {
        $class = new \ReflectionClass(Loop::class);
        $loop = $class->newInstanceWithoutConstructor();
        $class->getMethod('__construct')->invoke($loop, SystemClock::Instance, new \SplQueue());

        $expired = false;
        $loop->watchTimer(ms(20), static function () use (&$expired) {
            $expired = true;
        });
        $loop->runUntil(static function () use (&$expired, $loop) {
            // Allow early returns from the kernel wait, but stop a loop that spins.
            return $expired || $loop->currentTick === 'z';
        });

        Assert::true($expired);
        Assert::same($class->getProperty('poll')->getValue($loop), null);
    }

    public function burningCpuTakesRealTimeOutsideVirtualTime(): void
    {
        $start = now();
        burnCpu(ms(1));
        Assert::true(now()->sub($start) >= ms(1));
    }

    public function burningCpuRejectsANegativeDuration(): void
    {
        Expect::exception(\ValueError::class);
        virtualTime(static fn() => burnCpu(sec(-1)));
    }

    public function nestedClockCanStartAtTheOuterReading(): void
    {
        virtualTime(static function () {
            burnCpu(ms(250));
            $start = now();
            $deadline = $start->add(sec(2));

            virtualTime(static function () use ($start, $deadline) {
                Assert::equals(now(), $start);
                delay($deadline->sub(now()));
                Assert::equals(now(), $deadline);
            }, start: now());

            Assert::equals(now(), $start);
        });
    }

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
                    Assert::equals(now(), ZERO_DURATION);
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

    public function aReadyStreamWakesItsWaiterBeforeTimeJumps(): void
    {
        virtualTime(static function () {
            $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);
            \assert(\is_array($pair) && isset($pair[0], $pair[1]));

            $loop = Loop::get();
            $suspension = new Suspension();
            $streamId = $loop->watchStream($pair[0], Event::Write, $suspension);
            $timerId = $loop->watchTimer(sec(60), static fn() => Assert::fail('Timer ran before the stream wait.'));

            try {
                $suspension->suspend();
                Assert::equals(now(), ZERO_DURATION);
            } finally {
                $loop->cancel($timerId);
                $loop->cancel($streamId);
                fclose($pair[0]);
                fclose($pair[1]);
            }
        });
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
            virtualTime(static function () use (&$events) {
                async(static function (Group $group) use (&$events) {
                    $group->task(static function () use (&$events) {
                        $events[] = 'start';
                    });
                    Loop::get()->queue(static function () use (&$events) {
                        $events[] = 'callback';
                    });
                    checkpoint();
                    $events[] = 'wake';
                });
            }, $seed);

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
