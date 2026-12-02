<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Io\Poll\Event;
use Testo\Assert;
use Testo\Test;
use Thesis\AsyncX\Internal\Loop;
use Thesis\AsyncX\Internal\Suspension;
use function Thesis\AsyncX\Tests\thrown;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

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

    public function aDeadlockedShieldDoesNotKeepItsWorkerInTheTaskRegistry(): void
    {
        $before = \count(Internal\TASKS);

        try {
            virtualTime(static function () {
                async(static function (Group $group) {
                    $task = null;
                    $task = $group->task(static function () use (&$task) {
                        shield(static function () use (&$task) {
                            $task?->await();
                        });
                    });
                });
            });
        } catch (Deadlock) {
            Assert::count(Internal\TASKS, $before);

            return;
        }

        Assert::fail('Expected a deadlock.');
    }

    public function nestedRunReleasesRegistrationsEvenWithHandlesKept(): void
    {
        virtualTime(static function () {
            $target = new \ArrayIterator([]);
            $reference = \WeakReference::create($target);
            $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);
            \assert(\is_array($pair) && isset($pair[0], $pair[1]));
            $handles = [];
            $closedLoop = null;
            $suspension = new Suspension();
            $suspensionReference = \WeakReference::create($suspension);

            try {
                virtualTime(static function () use ($target, $pair, $suspension, &$handles, &$closedLoop) {
                    $loop = Loop::get();
                    $handles[] = $loop->watchTimer(sec(10), $target->rewind(...));
                    $loop->watchStream($pair[0], Event::Read, $suspension);
                    $closedLoop = $loop;
                    $loop->queue($target->rewind(...));

                    throw new \DomainException();
                });
            } catch (\DomainException) {
                unset($target, $suspension);
                Assert::instanceOf($closedLoop, Loop::class);
                Assert::same($suspensionReference->get(), null);
                Assert::same($reference->get(), null);
                foreach ($handles as $cancel) {
                    $closedLoop->cancel($cancel);
                }
                Assert::equals(now(), ZERO_DURATION);
            } finally {
                fclose($pair[0]);
                fclose($pair[1]);
            }
        });
    }
}
