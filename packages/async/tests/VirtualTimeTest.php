<?php

declare(strict_types=1);

namespace Thesis\Async;

use Io\Poll\Event;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Internal\Suspension;
use function Thesis\Async\Tests\socketPair;
use function Thesis\Async\Tests\thrown;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use const Thesis\Async\Internal\LOOP;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class VirtualTimeTest
{
    public function interruptingADelayReleasesItsFiberBeforeTheDeadline(): void
    {
        $fiber = new \Fiber(static function () {
            try {
                delay(sec(60));
            } catch (\DomainException) {
                return;
            }

            Assert::fail('The timer expired before the interruption.');
        });
        $fiber->start();
        $reference = \WeakReference::create($fiber);
        $fiber->throw(new \DomainException());
        unset($fiber);
        gc_collect_cycles();
        Assert::null($reference->get());
    }

    public function aShieldedTimerSurvivesCollectionWithoutACancellableWait(): void
    {
        $finished = false;
        virtualTime(static function () use (&$finished) {
            async(static function (Group $group) use (&$finished) {
                $group->task(static function () use (&$finished) {
                    shield(static fn() => delay(sec(2)));
                    $finished = true;
                });
                delay(sec(1));
                gc_collect_cycles();
            });
        });

        Assert::true($finished);
    }

    public function theLastVirtualCallRestoresRealTimeAfterAnException(): void
    {
        $clock = new Internal\Loop\Clock();
        $failure = new \RuntimeException();
        $run = static function () use ($clock, $failure) {
            $clock->virtualTime(static function () use ($clock, $failure) {
                $start = $clock->now;
                $clock->virtualTime(static fn() => $clock->block(ms(1)));
                Assert::true($clock->isVirtual);
                Assert::equals($clock->now, $start->add(ms(1)));

                throw $failure;
            });
        };

        Assert::same(thrown($run), $failure);
        Assert::false($clock->isVirtual);
    }

    public function cancellingAnUnknownOrAlreadyCancelledTimerReturnsFalse(): void
    {
        $id = LOOP->scheduleAfter(sec(1), static fn() => Assert::fail('Cancelled timer ran.'));
        Assert::true(LOOP->cancel($id));
        Assert::false(LOOP->cancel($id));
    }

    public function blockingForZeroLeavesTheVirtualClockAtItsReading(): void
    {
        virtualTime(static function () {
            $start = now();
            block(ZERO_DURATION);
            Assert::equals(now(), $start);
        });
    }

    public function timerUsesLoopTimeAndCanBeCancelledTwice(): void
    {
        virtualTime(static function () {
            $events = [];
            $start = now();
            $cancel = timer(sec(1), static function () use (&$events, $start) {
                $events[] = now()->sub($start)->seconds;
            });
            $unused = timer(sec(2), static fn() => Assert::fail('Cancelled timer fired.'));
            $unused();
            $unused();

            delay(sec(3));
            $cancel();
            Assert::same($events, [1]);
        });
    }

    public function immediateTimersAllowReadyWorkToRun(): void
    {
        virtualTime(static function () {
            $events = [];
            timer(ZERO_DURATION, static function () use (&$events) {
                queue(static function () use (&$events) {
                    $events[] = 'ready';
                });
                timer(ZERO_DURATION, static function () use (&$events) {
                    $events[] = 'timer';
                });
            });

            checkpoint();
            checkpoint();
            Assert::same($events, ['ready', 'timer']);
        });
    }

    public function aVirtualTimerAdvancesTheClockWithoutSpinning(): void
    {
        virtualTime(static function () {
            $start = now();
            $expired = false;
            $cancel = timer(ms(2), static function () use (&$expired) {
                $expired = true;
            });

            try {
                $ticks = 0;
                LOOP->runUntil(static function () use (&$expired, &$ticks) {
                    return $expired || ++$ticks >= 25;
                });
                Assert::true($expired);
                Assert::equals(now()->sub($start), ms(2));
            } finally {
                $cancel();
            }
        });
    }

    public function virtualTimeAdvancesToAnExistingTimer(): void
    {
        $done = new Deferred();
        $before = now();
        LOOP->scheduleAfter(sec(3600), static function () use ($done) {
            $done->complete(null);
        });
        virtualTime(static function () use ($done, $before) {
            $done->await();
            Assert::true(now() >= $before->add(sec(3600)));
        });
        Assert::true(now() >= $before->add(sec(3600)));
    }

    public function queuedCallbacksSurviveClockChanges(): void
    {
        $events = [];
        queue(static function () use (&$events) {
            $events[] = 'before';
        });
        virtualTime(static function () use (&$events) {
            checkpoint();
            queue(static function () use (&$events) {
                $events[] = 'after';
            });
        });
        Assert::same($events, ['before']);
        checkpoint();
        Assert::same($events, ['before', 'after']);
    }

    public function successiveRunsShareTheSystemLoop(): void
    {
        $loop = LOOP;
        $before = now();
        Assert::same(virtualTime(static fn() => LOOP), $loop);
        Assert::same(virtualTime(static fn() => LOOP), $loop);
        Assert::true(now() >= $before);
    }

    public function aBodyFailureLeavesItsTimerUsable(): void
    {
        $failure = new \DomainException();
        $done = new Deferred();
        $deadline = null;
        $run = static function () use ($failure, $done, &$deadline) {
            $deadline = now()->add(sec(10));
            LOOP->scheduleAfter(sec(10), static function () use ($done) {
                $done->complete(null);
            });
            block(sec(7));

            throw $failure;
        };

        Assert::same(thrown(static fn() => virtualTime($run)), $failure);
        \assert($deadline !== null);
        virtualTime(static function () use ($done, $deadline) {
            $expected = max(now(), $deadline);
            $done->await();
            Assert::equals(now(), $expected);
        });
    }

    public function blockingPassesTheDeadlineBeforeTheLoopRunsItsTimer(): void
    {
        virtualTime(static function () {
            $start = now();
            $reachedCheckpoint = false;

            try {
                timeout(sec(1), static function () use (&$reachedCheckpoint) {
                    block(sec(2));
                    $reachedCheckpoint = true;
                    checkpoint();
                    Assert::fail('Continued past the deadline.');
                });
            } catch (TimedOut) {
                Assert::true($reachedCheckpoint);
                Assert::equals(now()->sub($start), sec(2));
            }
        });
    }

    public function firstRealTimerWaitsWithoutSpinning(): void
    {
        $loop = LOOP;

        $expired = false;
        $loop->scheduleAfter(ms(20), static function () use (&$expired) {
            $expired = true;
        });
        $ticks = 0;
        $loop->runUntil(static function () use (&$expired, &$ticks) {
            // Allow early returns from the kernel wait, but stop a loop that spins.
            return $expired || ++$ticks >= 25;
        });

        Assert::true($expired);
    }

    public function blockingTakesRealTimeOutsideVirtualTime(): void
    {
        $start = now();
        block(ms(1));
        Assert::true(now()->sub($start) >= ms(1));
    }

    public function blockingRejectsANegativeDuration(): void
    {
        Expect::exception(\ValueError::class);
        virtualTime(static fn() => block(sec(-1)));
    }

    public function nestedRunSharesTheOuterDeadline(): void
    {
        virtualTime(static function () {
            $start = now();
            $error = thrown(static fn() => timeout(sec(2), static fn() => virtualTime(static fn() => delay(sec(5)))));
            Assert::instanceOf($error, TimedOut::class);
            Assert::equals(now()->sub($start), sec(2));
        });
    }

    public function overlappingTasksShareTimeUntilTheLastCallReturns(): void
    {
        $order = [];
        $before = now();
        all([
            static function () use (&$order) {
                virtualTime(static function () use (&$order) {
                    $order[] = 'first entered';
                    delay(sec(1));
                    $order[] = 'first left';
                });
            },
            static function () use (&$order) {
                virtualTime(static function () use (&$order) {
                    $start = now();
                    $order[] = 'second entered';
                    delay(sec(2));
                    Assert::equals(now()->sub($start), sec(2));
                    $order[] = 'second left';
                });
            },
        ]);

        Assert::same($order, ['first entered', 'second entered', 'first left', 'second left']);
        Assert::true(now()->sub($before) >= sec(2));
    }

    public function aReadyStreamWakesItsWaiterBeforeTimeJumps(): void
    {
        virtualTime(static function () {
            $pair = socketPair();

            $loop = LOOP;
            $suspension = new Suspension();
            $start = now();
            $streamId = $loop->watchStream($pair[0], Event::Write, $suspension);
            $timerId = $loop->scheduleAfter(sec(60), static fn() => Assert::fail('Timer ran before the stream wait.'));

            try {
                $suspension->suspend();
                Assert::equals(now(), $start);
            } finally {
                $loop->cancel($timerId);
                $loop->cancel($streamId);
                fclose($pair[0]);
                fclose($pair[1]);
            }
        });
    }
}
