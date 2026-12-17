<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Test;
use Time\Duration;
use Time\TimeException;
use function Thesis\Async\Tests\thrown;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class TimedShieldTest
{
    public function cleanupHasItsOwnDeadlineAndRestoresTheOriginalCancellation(): void
    {
        virtualTime(static function () {
            $start = now();
            $result = timeoutOr(sec(1), static function () {
                $outer = thrown(static fn() => delay(sec(10)));
                Assert::instanceOf($outer, Cancelled::class);
                $cleanup = static function () {
                    Assert::equals(remaining(), sec(2));
                    async(static fn() => delay(sec(10)));
                };
                $error = thrown(static fn() => shield($cleanup, timeout: sec(2)));
                Assert::instanceOf($error, TimedOut::class);
                Assert::equals($error->timeout, sec(2));
                Assert::false($error->getPrevious() === $outer);
                Assert::same(thrown(throwIfCancelled(...)), $outer);

                return 'unexpected';
            }, default: 'expired');

            Assert::same($result, 'expired');
            Assert::equals(now()->sub($start), sec(3));
        });
    }

    public function parentCancellationLeavesCleanupRunning(): void
    {
        virtualTime(static function () {
            $start = now();
            timeoutOr(sec(1), static function () {
                shield(static fn() => delay(sec(3)), timeout: sec(4));
                Assert::instanceOf(thrown(throwIfCancelled(...)), Cancelled::class);
            });
            Assert::equals(now()->sub($start), sec(3));
        });
    }

    public function cancelChildrenLeavesCleanupRunning(): void
    {
        virtualTime(static function () {
            async(static function (Group $owner) {
                onTimer(sec(1), $owner->cancelChildren(...));
                $start = now();
                shield(static fn() => delay(sec(2)), timeout: sec(3));
                Assert::equals(now()->sub($start), sec(2));
            });
        });
    }

    public function deadlineOverflowSkipsTheBody(): void
    {
        $limit = Duration::fromSeconds(9_223_372_035, 999_999_999);
        $body = static fn() => Assert::fail('The body ran without a deadline.');
        $run = static fn() => shield($body, timeout: $limit);
        Assert::instanceOf(thrown($run), TimeException::class);
        async(static function () use ($run, $limit, $body) {
            Assert::instanceOf(thrown($run), TimeException::class);
            // An ordinary call is already queued when arming the deadline fails.
            Assert::instanceOf(thrown(static fn() => timeout($limit, $body)), TimeException::class);
            checkpoint();
        });
    }

    public function aLoopFailureReachesTheTopLevelCaller(): void
    {
        $error = new \DomainException();
        queue(static fn() => throw $error);
        Assert::same(thrown(static fn() => shield(checkpoint(...), timeout: sec(1))), $error);
    }

    public function mainReportsADeadlockIfCleanupCannotFinishAfterExpiry(): void
    {
        virtualTime(static function () {
            /** @var Deferred<null> */
            $gate = new Deferred();
            $body = static fn() => shield($gate->await(...));

            try {
                Assert::instanceOf(thrown(static fn() => shield($body, timeout: sec(1))), Deadlock::class);
            } finally {
                $gate->complete(null);
                checkpoint();
            }
        });
    }

    public function aTimedShieldUsesTheCurrentFiberAndRestoresTheCallerAfterFailure(): void
    {
        $local = new FiberLocal('default');
        $scope = new ScopedValue('default');
        $read = static fn() => [$local->get(), $scope->get()];
        $local->with('fiber', static fn() => $scope->with('scope', static function () use ($read) {
            Assert::same(shield($read, timeout: sec(5)), ['default', 'scope']);
        }));

        async(static function () use ($local, $scope, $read) {
            $owner = Internal\Task::current();
            $local->with('fiber', static fn() => $scope->with('scope', static function () use ($read) {
                Assert::same(shield($read, timeout: sec(5)), ['fiber', 'scope']);
            }));
            $error = new \DomainException();
            Assert::same(thrown(static fn() => shield(static fn() => throw $error, timeout: sec(5))), $error);
            Assert::same(Internal\Task::current(), $owner);
            Assert::null(remaining());
        });
    }

    public function forceClosingTheWorkerRestoresTheCallerBeforeItsFinallyRuns(): void
    {
        $current = null;
        $caller = new Internal\Task(static function () use (&$current) {
            try {
                shield(static fn() => \Fiber::suspend(), timeout: sec(1));
            } finally {
                $current = Internal\Task::current();
            }
        }, kind: Internal\TaskKind::ShieldedCall);
        // Drive an unqueued caller so we can drop the worker inside the nested shield.
        $worker = new \Fiber($caller->run(...));
        $worker->start();
        Assert::true($worker->isSuspended());
        unset($worker);

        Assert::same($current, $caller);
    }

    public function aTemporaryCallableCanWaitInItsDestructorAfterParentCancellation(): void
    {
        virtualTime(static function () {
            /** @var Deferred<null> */
            $released = new Deferred();
            timeoutOr(sec(1), static function () use ($released) {
                try {
                    delay(sec(2));
                } finally {
                    shield(new readonly class ($released) {
                        /**
                         * @param Deferred<null> $released
                         */
                        public function __construct(
                            private Deferred $released,
                        ) {}

                        public function __invoke(): void {}

                        public function __destruct()
                        {
                            checkpoint();
                            $this->released->complete(null);
                        }
                    }, timeout: sec(1));
                }
            });
            Assert::true($released->isDone);
        });
    }

    public function anExpiredLimitSkipsTheBody(): void
    {
        $body = static fn() => Assert::fail('The expired body ran.');
        Assert::instanceOf(thrown(static fn() => shield($body, timeout: ZERO_DURATION)), TimedOut::class);
        async(static function () use ($body) {
            Assert::instanceOf(thrown(static fn() => shield($body, timeout: ZERO_DURATION)), TimedOut::class);
        });
    }
}
