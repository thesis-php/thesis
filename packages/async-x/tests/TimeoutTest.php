<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\AsyncX\Internal\Suspension;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO;

#[Test]
final class TimeoutTest
{
    public function returnsTheOperationResult(): void
    {
        Assert::same(timeout(sec(1), static function () {
            checkpoint();

            return 42;
        }), 42);
    }

    public function expiredLimitSkipsBody(): void
    {
        Expect::exception(TimedOut::class);
        timeout(ZERO, static fn() => Assert::fail('Expired operation started.'));
    }

    public function deadlineCoversChildrenAndJoinsTheirCleanup(): void
    {
        $closed = false;

        try {
            timeout(ms(10), static function (Group $group) use (&$closed) {
                $group->task(static function () use (&$closed) {
                    try {
                        delay(sec(2));
                    } finally {
                        shield(checkpoint(...));
                        $closed = true;
                    }
                });
            });
        } catch (TimedOut) {
            Assert::true($closed);

            return;
        }

        Assert::fail('Expected deadline.');
    }

    public function cleanupErrorWinsOverDeadline(): void
    {
        $error = new \DomainException();

        try {
            timeout(ms(5), static function () use ($error) {
                try {
                    delay(sec(2));
                } finally {
                    throw $error;
                }
            });
        } catch (\DomainException $caught) {
            Assert::same($caught, $error);
        }
    }

    public function interruptedCallerJoinsTheOperationBeforeRethrowing(): void
    {
        $events = [];
        $error = new \DomainException();
        $finished = new Suspension();
        $caller = new \Fiber(static function () use (&$events, $finished) {
            try {
                timeout(sec(10), static function () use (&$events) {
                    try {
                        delay(sec(10));
                    } finally {
                        shield(checkpoint(...));
                        $events[] = 'cleaned';
                    }
                });
            } catch (\DomainException $caught) {
                $events[] = $caught;
            }

            $finished->resume();
        });

        $caller->start();
        checkpoint();
        $caller->throw($error);

        Assert::true($caller->isSuspended());
        $finished->suspend();
        Assert::true($caller->isTerminated());
        Assert::same($events, ['cleaned', $error]);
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
