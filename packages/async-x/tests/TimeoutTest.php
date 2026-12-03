<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\AsyncX\Internal\Suspension;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class TimeoutTest
{
    public function readsTheNearestDeadline(): void
    {
        virtualTime(static function () {
            Assert::same(remaining(), null);
            timeoutOr(sec(5), static function (Group $group) {
                delay(sec(2));
                Assert::equals($group->task(remaining(...))->await(), sec(3));
                Assert::equals(timeoutOr(sec(10), remaining(...)), sec(3));
                Assert::equals(timeout(sec(1), remaining(...)), sec(1));
                Assert::same(shield(remaining(...)), null);
                block(sec(4));
                Assert::equals(remaining(), ZERO_DURATION);
            });
        });
    }

    public function returnsTheBodyResult(): void
    {
        Assert::same(timeout(sec(1), static function () {
            checkpoint();

            return 42;
        }), 42);
    }

    public function timeoutOrReturnsTheBodyResult(): void
    {
        Assert::same(timeoutOr(sec(1), static fn(Group $group) => $group->task(static fn() => 42)->await()), 42);
    }

    public function timeoutOrReturnsTheDefaultOnExpiry(): void
    {
        $body = static fn() => Assert::fail('The body ran after the deadline.');
        Assert::same(timeoutOr(ZERO_DURATION, $body), null);
        $default = new \stdClass();
        Assert::same(timeoutOr(ZERO_DURATION, $body, default: $default), $default);
    }

    public function timeoutOrPropagatesNestedTimeout(): void
    {
        Expect::exception(TimedOut::class);
        timeoutOr(sec(1), static fn() => timeout(ZERO_DURATION, static fn() => 42));
    }

    public function expiredLimitSkipsBody(): void
    {
        Expect::exception(TimedOut::class);
        timeout(ZERO_DURATION, static fn() => Assert::fail('The body ran after the deadline.'));
    }

    public function deadlineCoversChildrenAndJoinsTheirCleanup(): void
    {
        $closed = false;
        $cancellation = null;

        try {
            timeout(ms(10), static function (Group $group) use (&$closed, &$cancellation) {
                $group->task(static function () use (&$closed, &$cancellation) {
                    try {
                        delay(sec(2));
                    } catch (Cancelled $error) {
                        $cancellation = $error;

                        throw $error;
                    } finally {
                        shield(checkpoint(...));
                        $closed = true;
                    }
                });
            });
        } catch (TimedOut $error) {
            Assert::true($closed);
            Assert::equals($error->timeout, ms(10));
            Assert::instanceOf($error->getPrevious(), Cancelled::class);
            Assert::same($error->getPrevious(), $cancellation);

            return;
        }

        Assert::fail('Expected deadline.');
    }

    public function cleanupErrorWinsOverDeadline(): void
    {
        $error = new \DomainException();
        Expect::exception($error, same: true);

        timeout(ms(5), static function () use ($error) {
            try {
                delay(sec(2));
            } finally {
                throw $error;
            }
        });
    }

    public function secondInterruptionEndsTheTimeoutCleanupJoin(): void
    {
        $events = [];
        $error = new \DomainException();
        $second = new \DomainException('again');
        $completionSuspension = new Suspension();
        $caller = new \Fiber(static function () use (&$events, $completionSuspension) {
            try {
                timeout(sec(10), static function () use (&$events, $completionSuspension) {
                    try {
                        delay(sec(10));
                    } finally {
                        shield(checkpoint(...));
                        $events[] = 'cleaned';
                        $completionSuspension->wake();
                    }
                });
            } catch (\DomainException $caught) {
                $events[] = $caught;
            }
        });

        $caller->start();
        checkpoint();
        $caller->throw($error);
        $caller->throw($second);

        Assert::true($caller->isTerminated());
        Assert::same($second->getPrevious(), $error);
        $completionSuspension->suspend();
        Assert::same($events, [$second, 'cleaned']);
    }

    public function parentCancellationJoinsCleanupBeforeReachingCaller(): void
    {
        async(static function (Group $scope) {
            $events = [];
            $started = false;
            $parent = $scope->task(static function () use (&$events, &$started) {
                try {
                    timeout(sec(2), static function () use (&$events, &$started) {
                        $started = true;

                        try {
                            delay(sec(2));
                        } finally {
                            shield(checkpoint(...));
                            $events[] = 'cleaned';
                        }
                    });
                } catch (Cancelled) {
                    $events[] = 'cancelled';
                }
            });

            while (!$started) {
                checkpoint();
            }

            $parent->cancel();

            try {
                $parent->await();
            } catch (TaskCancelled) {
            }

            Assert::same($events, ['cleaned', 'cancelled']);
        });
    }
}
