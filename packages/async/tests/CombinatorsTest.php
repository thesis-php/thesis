<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Suppressed;
use function Thesis\Async\Tests\thrown;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
final class CombinatorsTest
{
    public function cancellingTheWholeAllSettledCallLeavesTheCallerActive(): void
    {
        async(static function (Group $group) {
            queue($group->cancelChildren(...));
            $error = thrown(static fn() => allSettled([static fn() => 1]));
            Assert::instanceOf($error, TaskCancelled::class);
            throwIfCancelled();
        });
    }

    public function combinatorsTreatAnotherTasksCancellationAsAnInputFailure(): void
    {
        $error = thrown(static fn() => timeout(\Thesis\Time\ZERO_DURATION, static fn() => null))->getPrevious();
        \assert($error instanceof Cancelled);
        $tasks = [static fn() => throw $error, static fn() => 42];

        $outcomes = allSettled($tasks);
        Assert::same($outcomes[0]->error, $error);
        Assert::same($outcomes[1]->get(), 42);
        Assert::same(race($tasks), 42);
    }

    public function childFailureDeterminesTheInputOutcome(): void
    {
        $error = new \DomainException();
        $branch = static function (Group $group) use ($error) {
            $group->task(static fn() => throw $error);

            return 1;
        };
        $tasks = ['failed' => $branch, 'ok' => static fn() => 2];

        Assert::same(thrown(static fn() => all($tasks)), $error);
        $outcomes = allSettled($tasks);
        Assert::same($outcomes['failed']->error, $error);
        Assert::same($outcomes['ok']->get(), 2);
        Assert::same(thrown(static fn() => race([$branch])), $error);
        Assert::same(some(1, $tasks), ['ok' => 2]);
    }

    public function quorumCancelsAndJoinsTheLosingInputsChildren(): void
    {
        virtualTime(static function () {
            $cleaned = false;
            $slow = static function (Group $group) use (&$cleaned) {
                $group->task(static function () use (&$cleaned) {
                    try {
                        delay(sec(10));
                    } catch (Cancelled) {
                        shield(checkpoint(...));
                        $cleaned = true;
                    }
                });

                return 1;
            };
            $fast = static function () {
                delay(ms(1));

                return 2;
            };

            Assert::same(some(1, [$slow, $fast]), [1 => 2]);
            Assert::true($cleaned);
        });
    }

    public function preservesKeysAndCollectsThrowableValues(): void
    {
        $error = new \DomainException();
        $tasks = [
            7 => static function () use ($error) {
                checkpoint();

                return $error;
            },
            'null' => static fn() => null,
        ];

        Assert::same(all($tasks), [7 => $error, 'null' => null]);
        $tasks['failed'] = static fn() => throw $error;
        $outcomes = allSettled($tasks);
        Assert::same(array_keys($outcomes), [7, 'null', 'failed']);
        Assert::same($outcomes[7]->value, $error);
        Assert::same($outcomes[7]->get(), $error);
        Assert::same($outcomes['null']->error, null);
        Assert::same($outcomes['null']->get(), null);
        Assert::same($outcomes['failed']->value, null);
        Assert::same(thrown($outcomes['failed']->get(...)), $error);
    }

    public function joinsLosersBeforeReturningOrThrowing(): void
    {
        virtualTime(static function () {
            $error = new \DomainException();
            $cleaned = 0;
            $slow = static function () use (&$cleaned) {
                try {
                    delay(sec(10));
                    Assert::fail('Expected cancellation.');
                } finally {
                    shield(checkpoint(...));
                    ++$cleaned;
                }
            };
            $fail = static function () use ($error) {
                delay(ms(1));

                throw $error;
            };
            Assert::same(thrown(static fn() => all([$slow, $fail])), $error);
            Assert::same($cleaned, 1);
            Assert::null(race([$slow, $fail, static function () {
                delay(ms(2));

                return null;
            }]));
            Assert::same($cleaned, 2);
        });
    }

    public function rethrowsFirstRaceFailureInCompletionOrder(): void
    {
        $early = new \DomainException();
        $late = new \RuntimeException();
        $caught = thrown(static fn() => race([
            static function () use ($late) {
                checkpoint();

                throw $late;
            },
            static fn() => throw $early,
        ]));

        Assert::same($caught, $early);
        Assert::same(Suppressed::all($caught), [$late]);
    }

    public function quorumDecidesWhetherToKeepALosersCleanupFailure(): void
    {
        $cleanup = new \RuntimeException();
        $slow = static function () use ($cleanup) {
            try {
                new Deferred()->await();
            } catch (Cancelled) {
                throw $cleanup;
            }
        };

        Assert::same(race([$slow, static fn() => 42]), 42);

        $failure = new \DomainException();
        Assert::same(thrown(static fn() => some(2, [$slow, static fn() => throw $failure])), $failure);
        Assert::same(Suppressed::all($failure), [$cleanup]);
    }

    public function deadlineDuringRaceKeepsCleanupFailuresWithoutAWinner(): void
    {
        $cleanup = new \RuntimeException();
        $slow = static function () use ($cleanup) {
            try {
                delay(sec(10));
            } catch (Cancelled) {
                throw $cleanup;
            }
        };

        Expect::exception($cleanup, same: true);
        virtualTime(static fn() => timeoutOr(sec(1), static fn() => race([$slow, static fn() => delay(sec(10))])));
    }

    public function acceptsAwaitAsACallable(): void
    {
        async(static function (Group $group) {
            $value = $group->task(static fn() => 42);
            $inputs = ['task' => $value->await(...), 'call' => static fn() => null];
            Assert::same(all($inputs), ['task' => 42, 'call' => null]);
            $outcomes = allSettled($inputs);
            Assert::same($outcomes['task']->get(), 42);
            Assert::same($outcomes['call']->get(), null);
            Assert::same(race([$value->await(...)]), 42);
            Assert::same(all([static fn() => $value]), [$value]);
        });
    }

    public function losingAWaitLeavesTheOriginalTaskRunning(): void
    {
        virtualTime(static fn() => async(static function (Group $group) {
            $slow = $group->task(static function () {
                delay(sec(1));

                return 42;
            });

            Assert::same(race([$slow->await(...), static fn() => 7]), 7);
            Assert::same($slow->await(), 42);
        }));
    }

    public function quorumReturnsKeysInCompletionOrder(): void
    {
        virtualTime(static function () {
            $slow = static function () {
                delay(sec(10));

                return 1;
            };
            $second = static function () {
                delay(sec(1));

                return null;
            };

            $tasks = ['slow' => $slow, 'second' => $second, 7 => static fn() => 3];
            Assert::same(some(2, $tasks), [7 => 3, 'second' => null]);
        });
    }

    public function impossibleQuorumCancelsAndJoinsRemainingTasks(): void
    {
        $cleaned = false;
        $slow = static function () use (&$cleaned) {
            try {
                new Deferred()->await();
            } catch (Cancelled) {
                $cleaned = true;
            }
        };
        $error = new \DomainException();
        Assert::same(thrown(static fn() => some(2, [$slow, static fn() => throw $error])), $error);
        Assert::true($cleaned);
    }

    public function boundedWorkersShareASuspendingIterator(): void
    {
        $items = static function () {
            yield 'x' => 1;
            checkpoint();
            yield 'y' => 2;
            yield 'x' => 3;
        };
        $peak = 0;
        $running = 0;
        virtualTime(static function () use ($items, &$peak, &$running) {
            $seen = [];
            $values = map($items(), 2, static function (int $value) use (&$peak, &$running, &$seen) {
                Assert::false(isset($seen[$value]));
                $seen[$value] = true;
                $peak = max($peak, ++$running);
                delay(sec(4 - $value));
                --$running;

                return $value;
            });
            Assert::same($values, ['x' => 3, 'y' => 2]);
        });
        Assert::same($peak, 2);

        $calls = 0;
        each($items(), 1, static function (...$args) use (&$calls) {
            Assert::same($args, [++$calls]);
        });
        Assert::same($calls, 3);
    }

    public function workerFailureStopsPullingBeforeTheCurrentItemIsReleased(): void
    {
        $items = (static function () {
            yield new class {
                public function __destruct()
                {
                    shield(checkpoint(...));
                }
            };
            yield 2;
            yield 3;
        })();
        $failure = new \DomainException();
        $seen = [];

        $caught = thrown(static function () use ($items, $failure, &$seen) {
            each($items, 2, static function (object|int $item) use ($failure, &$seen) {
                if (\is_object($item)) {
                    checkpoint();

                    throw $failure;
                }

                Assert::same($seen, []);
                $seen[] = $item;
                checkpoint();
            });
        });

        Assert::same($caught, $failure);
        Assert::same($seen, [2]);
    }

    public function mapKeepsInputOrderWhenReleasingAnItemSuspends(): void
    {
        $items = (static function () {
            yield 'a' => new class {
                public function __destruct()
                {
                    checkpoint();
                }
            };
            yield 'b' => 2;
            yield 'c' => 3;
        })();

        $calls = 0;
        $result = map($items, 2, static function (object|int $item) use (&$calls) {
            Assert::true(++$calls <= 3);

            return true;
        });
        Assert::same($result, ['a' => true, 'b' => true, 'c' => true]);
    }

    public function aGeneratorThatCancelsItsOwnerCannotDeliverItsNextItem(): void
    {
        $seen = [];
        async(static function (Group $root) use (&$seen) {
            $owner = $root->task(static function () use (&$owner, &$seen) {
                $items = (static function () use (&$owner) {
                    \assert($owner !== null);
                    $owner->cancel();

                    yield 1;
                })();
                each($items, 1, static function (int $item) use (&$seen) {
                    $seen[] = $item;
                });
            });
        });
        Assert::same($seen, []);
    }

    public function cancellingInsideTheCallbackStopsTheGeneratorBeforeItsNextPull(): void
    {
        $pulled = [];
        async(static function (Group $root) use (&$pulled) {
            $root->task(static function () use ($root, &$pulled) {
                $items = (static function () use (&$pulled) {
                    $pulled[] = 1;
                    yield 1;
                    $pulled[] = 2;
                    yield 2;
                })();
                each($items, 1, $root->cancelChildren(...));
            });
        });
        Assert::same($pulled, [1]);
    }

    public function idleWorkersCanLaterFillTheConcurrencyLimit(): void
    {
        $running = 0;
        $peak = 0;
        virtualTime(static function () use (&$running, &$peak) {
            $seen = [];
            each(range(1, 8), 3, static function (int $item) use (&$running, &$peak, &$seen) {
                Assert::false(isset($seen[$item]));
                $seen[$item] = true;
                $peak = max($peak, ++$running);

                if ($item > 2) {
                    delay(sec(1));
                }
                --$running;
            });
        });
        Assert::same($peak, 3);
    }

    public function handlesEmptyInput(): void
    {
        /** @var list<callable(): int> */
        $tasks = [];
        Assert::same(all($tasks), []);
        Assert::same(allSettled($tasks), []);
    }

    public function someRejectsFewerTasksThanRequested(): void
    {
        Expect::exception(\ValueError::class);
        some(2, [static fn() => 1]);
    }
}
