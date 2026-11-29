<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO;

#[Test]
final class DaemonTest
{
    public function ownerKeepsDaemonUntilLastTaskFinishesAndWaitsForCleanup(): void
    {
        $events = [];
        task(static function () use (&$events) {
            daemon(static function () use (&$events) {
                try {
                    delay(sec(2));
                    Assert::fail('Expected daemon cancellation.');
                } finally {
                    shield(static fn() => delay(ZERO));
                    $events[] = 'daemon stopped';
                }
            });
            task(static function () use (&$events) {
                delay(ZERO);
                $events[] = 'child finished';
            });
            $events[] = 'body finished';
        })->await();
        $events[] = 'owner joined';

        Assert::same($events, ['body finished', 'child finished', 'daemon stopped', 'owner joined']);
    }

    public function explicitOwnerKeepsDaemonAfterCallerFinishes(): void
    {
        task(static function (Group $owner) {
            $daemon = task(static fn() => $owner->daemon(static function () {
                delay(ZERO);

                return 42;
            }))->await();

            Assert::same($daemon->await(), 42);
        })->await();
    }

    public function daemonCancelledBeforeStartSkipsBody(): void
    {
        $daemon = task(static fn() => daemon(static fn() => Assert::fail('Daemon started.')))->await();

        Expect::exception(TaskCancelled::class);
        $daemon->await();
    }

    public function ownerReportsDaemonCleanupFailure(): void
    {
        Expect::exception(\DomainException::class)->withMessage('cleanup failed');
        task(static function () {
            daemon(static function () {
                try {
                    delay(sec(2));
                } finally {
                    throw new \DomainException('cleanup failed');
                }
            });
            delay(ZERO);
        })->await();
    }

    public function stoppingOwnerRejectsNewChildren(): void
    {
        $rejected = [];
        task(static function (Group $owner) use (&$rejected) {
            daemon(static function () use ($owner, &$rejected) {
                try {
                    delay(sec(2));
                } finally {
                    foreach ([$owner->task(...), $owner->daemon(...)] as $start) {
                        try {
                            $start(static fn() => Assert::fail('Child started during shutdown.'));
                        } catch (\LogicException) {
                            $rejected[] = true;
                        }
                    }
                }
            });
            delay(ZERO);
        })->await();

        Assert::same($rejected, [true, true]);
    }

    public function daemonNeedsAnOwner(): void
    {
        Expect::exception(\LogicException::class);
        daemon(static fn() => null);
    }
}
