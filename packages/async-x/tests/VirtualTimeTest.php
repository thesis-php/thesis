<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Io\Poll\Event;
use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\AsyncX\Internal\Suspension;
use function Thesis\AsyncX\Tests\thrown;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use const Thesis\AsyncX\Internal\LOOP;

#[Test]
final class VirtualTimeTest
{
    public function virtualTimeAdvancesToAnExistingTimer(): void
    {
        $done = new Deferred();
        $before = now();
        LOOP->watchTimer(sec(3600), static function () use ($done) {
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
        defer(static function () use (&$events) {
            $events[] = 'before';
        });
        virtualTime(static function () use (&$events) {
            checkpoint();
            defer(static function () use (&$events) {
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
            LOOP->watchTimer(sec(10), static function () use ($done) {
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
        $loop->watchTimer(ms(20), static function () use (&$expired) {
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
            $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);
            \assert(\is_array($pair) && isset($pair[0], $pair[1]));

            $loop = LOOP;
            $suspension = new Suspension();
            $start = now();
            $streamId = $loop->watchStream($pair[0], Event::Write, $suspension);
            $timerId = $loop->watchTimer(sec(60), static fn() => Assert::fail('Timer ran before the stream wait.'));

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
