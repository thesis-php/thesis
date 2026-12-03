<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Internal\Suspension;
use function Thesis\AsyncX\Tests\thrown;
use function Thesis\Time\sec;

#[Test]
final class DeadlockTest
{
    public function deadlockShowsTheTaskWaitAndJoinsItsCleanup(): void
    {
        $cleaned = false;
        $line = 0;

        try {
            virtualTime(static function () use (&$cleaned, &$line) {
                async(static function (Group $group) use (&$cleaned, &$line) {
                    $task = null;
                    $task = $group->task(static function () use (&$task, &$cleaned, &$line) {
                        try {
                            $line = __LINE__ + 1;
                            $task?->await();
                        } finally {
                            shield(static fn() => delay(sec(1)));
                            $cleaned = true;
                        }
                    });
                });
            });
        } catch (Deadlock $error) {
            Assert::true(str_contains($error->getMessage(), __FILE__ . ':' . $line));
            Assert::true($cleaned);

            return;
        }

        Assert::fail('Expected a deadlock.');
    }

    public function caughtDeadlockReleasesTheLockInItsTrace(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        \assert($previous !== false);

        try {
            $mutex = new LocalMutex();
            $suspension = new Suspension();
            $wait = static function (Lock $lock) use ($suspension) {
                Assert::instanceOf(thrown($suspension->suspend(...)), Deadlock::class);
            };

            $wait($mutex->acquire());
            Assert::true($mutex->acquire()->release());
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public function mainReportsADeadlockDuringCleanup(): void
    {
        $cleanup = new Suspension();
        $body = static function () use ($cleanup) {
            $mutex = new LocalMutex();
            $lock = $mutex->acquire();

            try {
                $mutex->acquire();
            } finally {
                $lock->release();
                shield($cleanup->suspend(...));
            }
        };

        try {
            Assert::instanceOf(thrown(static fn() => async($body)), Deadlock::class);
        } finally {
            $cleanup->wake();
            checkpoint();
        }
    }

    public function shieldedWorkersCanFinishAfterADeadlock(): void
    {
        /** @var Deferred<null> */
        $deferred = new Deferred();
        $finished = 0;
        $before = \count(Internal\TASKS);
        $body = static function (Group $group) use ($deferred, &$finished) {
            for ($i = 0; $i < 8; ++$i) {
                $group->task(static function () use ($deferred, &$finished) {
                    shield($deferred->await(...));
                    ++$finished;
                });
            }
        };

        try {
            Assert::instanceOf(thrown(static fn() => async($body)), Deadlock::class);
            Assert::same($finished, 0);
        } finally {
            $deferred->complete(null);
            checkpoint();
        }

        Assert::same($finished, 8);
        Assert::count(Internal\TASKS, $before);
    }
}
