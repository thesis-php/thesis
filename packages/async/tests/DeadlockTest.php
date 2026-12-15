<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Internal\Suspension;
use function Thesis\Async\Tests\thrown;
use function Thesis\Time\sec;

#[Test]
final class DeadlockTest
{
    public function aSiblingDirectoryWithTheSourcePrefixIsACaller(): void
    {
        $source = \dirname(__DIR__) . '/src';
        $locate = new \ReflectionMethod(Deadlock::class, 'waitLocation');
        $frames = [
            ['file' => $source . '/async.php', 'line' => 10],
            ['file' => $source . '-extension/app.php', 'line' => 20],
        ];
        Assert::same($locate->invoke(null, $frames), $source . '-extension/app.php:20');
    }

    public function aWatchdogAloneCannotKeepAWaitAlive(): void
    {
        $id = Internal\LOOP->scheduleAfter(
            duration: \Thesis\Time\ZERO_DURATION,
            onExpiry: static fn() => Assert::fail('The watchdog ran with no work left.'),
            referenced: false,
        );

        try {
            Assert::instanceOf(thrown(static fn() => new Deferred()->await()), Deadlock::class);
        } finally {
            Internal\LOOP->cancel($id);
        }
    }

    public function aDeadlockInMainReportsTheCallSite(): void
    {
        $line = __LINE__ + 1;
        $error = thrown(static fn() => new Deferred()->await());
        $expected = "The loop has no work that can complete the wait.\n" . __FILE__ . ':' . $line;
        Assert::same($error->getMessage(), $expected);
    }

    public function aMutexDeadlockReportsTheCaller(): void
    {
        $mutex = new Mutex();
        $lock = $mutex->acquire();
        $line = __LINE__ + 1;
        $error = thrown(static fn() => $mutex->acquire());
        $lock->release();

        Assert::instanceOf($error, Deadlock::class);
        $expected = "The loop has no work that can complete the wait.\n" . __FILE__ . ':' . $line;
        Assert::same($error->getMessage(), $expected);
    }

    public function theRunningTaskIsNotListedAsSuspended(): void
    {
        async(static function () {
            $line = __LINE__ + 1;
            $error = Deadlock::inLoop();
            $expected = "The loop has no work that can complete the wait.\n" . __FILE__ . ':' . $line;
            Assert::same($error->getMessage(), $expected);
        });
    }

    public function deadlockShowsTheTaskWaitAndJoinsItsCleanup(): void
    {
        $cleaned = false;
        $line = 0;

        $body = static function () use (&$cleaned, &$line) {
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
        };

        $error = thrown(static fn() => virtualTime($body));
        Assert::instanceOf($error, Deadlock::class);
        Assert::true(str_contains($error->getMessage(), __FILE__ . ':' . $line));
        Assert::true($cleaned);
    }

    public function caughtDeadlockReleasesTheLockInItsTrace(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        \assert($previous !== false);

        try {
            $mutex = new Mutex();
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
            $mutex = new Mutex();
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
        $tasks = new \WeakMap();
        $body = static function (Group $group) use ($deferred, $tasks, &$finished) {
            for ($i = 0; $i < 8; ++$i) {
                $task = $group->task(static function () use ($deferred, &$finished) {
                    shield($deferred->await(...));
                    ++$finished;
                });
                $tasks[$task] = true;
            }
        };

        try {
            Assert::instanceOf(thrown(static fn() => async($body)), Deadlock::class);
            Assert::same($finished, 0);
            Assert::count($tasks, 8);
        } finally {
            $deferred->complete(null);
            checkpoint();
        }

        Assert::same($finished, 8);
        Assert::count($tasks, 0);
    }

    public function aChildCanFailAfterTheDeadlockedParentHasBeenReleased(): void
    {
        /** @var Deferred<null> */
        $gate = new Deferred();
        $failure = new \DomainException();
        $run = static function () use ($gate, $failure, &$child, &$parent) {
            async(static function (Group $group) use ($gate, $failure, &$child, &$parent) {
                $parent = \WeakReference::create($group);
                $child = $group->task(static function () use ($gate, $failure) {
                    shield($gate->await(...));

                    throw $failure;
                });
            });
        };

        Assert::instanceOf(thrown($run), Deadlock::class);
        gc_collect_cycles();
        \assert($parent !== null && $child !== null);
        Assert::true($parent->get() === null);
        $gate->complete(null);
        Assert::same(thrown($child->await(...)), $failure);
    }
}
