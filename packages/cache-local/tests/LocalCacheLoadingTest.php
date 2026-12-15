<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\TimedOut;
use Thesis\TestoPlugin\RandomizeSchedule;
use Thesis\TestoPlugin\VirtualTime;
use function Thesis\Async\async;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Cache\Local\Tests\thrown;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

#[Test]
#[VirtualTime, RandomizeSchedule]
final class LocalCacheLoadingTest
{
    public function readersSeeAnIntermediateWriteWithoutWaitingForTheLoad(): void
    {
        $cache = new LocalCache();

        $read = async(static function (Group $group) use ($cache) {
            $group->task(static fn() => $cache->getOrCompute('a', static function () use ($cache) {
                $cache->set('a', 'intermediate');
                delay(sec(1));

                return 'final';
            }));
            delay(ms(1));

            return [$cache->get('a'), $cache->getOrCompute('a', static fn() => 'miss')];
        });

        Assert::same($read, ['intermediate', 'intermediate']);
        Assert::same($cache->get('a'), 'final');
    }

    public function storesWithTtl(): void
    {
        $cache = new LocalCache();

        $cache->getOrCompute('a', static fn() => 1, sec(10));
        $beforeExpiry = $cache->get('a');
        delay(sec(10));

        Assert::same($beforeExpiry, 1);
        Assert::null($cache->get('a'));
    }

    public function ttlCanSkipCachingNull(): void
    {
        $cache = new LocalCache();
        $ttl = static fn(mixed $value) => $value === null ? ZERO_DURATION : null;

        $value = $cache->getOrCompute('a', static fn() => null, $ttl);

        Assert::null($value);
        Assert::same($cache->get('a', 'missing'), 'missing');
    }

    public function storedNullIsHit(): void
    {
        $cache = new LocalCache();
        $cache->set('a', null);

        $value = $cache->getOrCompute('a', static fn() => Assert::fail('Computed on a hit.'));

        Assert::null($value);
    }

    public function concurrentCallersOfKeyComputeOnce(): void
    {
        $cache = new LocalCache();
        $computations = 0;
        $compute = static function () use (&$computations) {
            delay(sec(1));

            return ++$computations;
        };

        $values = async(static function (Group $group) use ($cache, $compute) {
            $tasks = [];

            for ($i = 0; $i < 5; ++$i) {
                $tasks[] = $group->task(static fn() => $cache->getOrCompute('a', $compute));
            }

            return array_map(static fn($task) => $task->await(), $tasks);
        });

        Assert::same($computations, 1);
        Assert::same($values, [1, 1, 1, 1, 1]);
    }

    public function concurrentMissWaitsForTtlAndReusesTheValue(): void
    {
        $cache = new LocalCache();
        $calls = 0;
        $ttl = static function () use (&$calls) {
            ++$calls;
            delay(sec(1));

            return ms(100);
        };

        $value = async(static function (Group $group) use ($cache, $ttl) {
            $group->task(static fn() => $cache->getOrCompute('a', static fn() => 'first', $ttl));
            delay(ms(1));

            return $cache->getOrCompute('a', static fn() => 'second', $ttl);
        });

        Assert::same($calls, 1);
        Assert::same($value, 'first');
        Assert::same($cache->get('a'), 'first');
    }

    public function keysComputeConcurrently(): void
    {
        $cache = new LocalCache();

        $start = now();
        async(static function (Group $group) use ($cache) {
            foreach (['a', 'b'] as $key) {
                $group->task(static fn() => $cache->getOrCompute($key, static fn() => delay(sec(1))));
            }
        });
        $elapsed = now()->sub($start);

        Assert::equals($elapsed, sec(1));
    }

    public function failureStoresNothingAndNextCallerComputes(): void
    {
        $cache = new LocalCache();
        $failure = new \RuntimeException('Failed to compute.');

        $exception = thrown(static fn() => $cache->getOrCompute('a', static fn() => throw $failure));
        $missing = $cache->get('a', 'missing');
        $value = $cache->getOrCompute('a', static fn() => 'computed');

        Assert::same($exception, $failure);
        Assert::same($missing, 'missing');
        Assert::same($value, 'computed');
    }

    public function cancelledComputationLetsNextWaiterCompute(): void
    {
        $cache = new LocalCache();

        [$first, $second] = async(static function (Group $group) use ($cache) {
            $first = $group->task(static fn() => thrown(static fn() => timeout(
                limit: sec(1),
                body: static fn() => $cache->getOrCompute('a', static fn() => delay(sec(10))),
            )));
            $second = $group->task(static function () use ($cache) {
                delay(ms(500));

                return $cache->getOrCompute('a', static fn() => 'second');
            });

            return [$first->await(), $second->await()];
        });

        Assert::instanceOf($first, TimedOut::class);
        Assert::same($second, 'second');
        Assert::same($cache->get('a'), 'second');
    }

    public function shieldedComputationCanFillTheCacheAfterItsDeadline(): void
    {
        $cache = new LocalCache();
        $compute = static fn() => shield(static function () {
            delay(sec(2));

            return 'loaded';
        });

        $failure = thrown(static fn() => timeout(sec(1), static fn() => $cache->getOrCompute('a', $compute)));

        Assert::instanceOf($failure, TimedOut::class);
        Assert::same($cache->get('a'), 'loaded');
    }

    public function onlyOneWaitingTaskTakesTheLoadedValue(): void
    {
        $cache = new LocalCache();

        $values = async(static function (Group $group) use ($cache) {
            $group->task(static fn() => $cache->getOrCompute('a', static function () use ($cache) {
                $cache->set('a', 'intermediate');
                delay(sec(1));

                return 'loaded';
            }));
            delay(ms(1));
            $first = $group->task(static fn() => $cache->take('a', 'missing'));
            $second = $group->task(static fn() => $cache->take('a', 'missing'));

            return [$first->await(), $second->await()];
        });
        sort($values);

        Assert::same($values, ['loaded', 'missing']);
        Assert::null($cache->get('a'));
    }

    public function cancelledTakeLeavesTheLoadedValueAlone(): void
    {
        $cache = new LocalCache();

        $failure = async(static function (Group $group) use ($cache) {
            $group->task(static fn() => $cache->getOrCompute('a', static function () {
                delay(sec(1));

                return 'loaded';
            }));
            delay(ms(1));

            return thrown(static fn() => timeout(ms(10), static fn() => $cache->take('a')));
        });

        Assert::instanceOf($failure, TimedOut::class);
        Assert::same($cache->get('a'), 'loaded');
    }

    public function deleteWaitsForComputationAndWins(): void
    {
        $cache = new LocalCache();

        $deletedAfter = async(static function (Group $group) use ($cache) {
            $start = now();
            $group->task(static fn() => $cache->getOrCompute('a', static function () {
                delay(sec(1));

                return 'stale';
            }));
            $delete = $group->task(static function () use ($cache, $start) {
                delay(ms(500));
                $cache->delete('a');

                return now()->sub($start);
            });

            return $delete->await();
        });

        Assert::equals($deletedAfter, sec(1));
        Assert::same($cache->get('a', 'missing'), 'missing');
    }

    public function setWaitsForComputationAndWins(): void
    {
        $cache = new LocalCache();

        async(static function (Group $group) use ($cache) {
            $group->task(static fn() => $cache->getOrCompute('a', static function () {
                delay(sec(1));

                return 'stale';
            }));
            $group->task(static function () use ($cache) {
                delay(ms(500));
                $cache->set('a', 'fresh');
            });
        });

        Assert::same($cache->get('a'), 'fresh');
    }

    public function aNewMissCannotOvertakeAWaitingWriter(): void
    {
        $cache = new LocalCache();

        $next = async(static function (Group $group) use ($cache) {
            $writer = $group->task(static function () use ($cache) {
                delay(ms(1));
                $cache->set('a', 'fresh');
            });
            $cache->getOrCompute('a', static fn() => delay(sec(1)), ZERO_DURATION);
            Assert::false($writer->isDone);

            return $cache->getOrCompute('a', static fn() => 'overtook the writer');
        });

        Assert::same($next, 'fresh');
    }

    public function deleteCannotOvertakeAWaitingWriter(): void
    {
        $cache = new LocalCache();

        async(static function (Group $group) use ($cache) {
            $writer = $group->task(static function () use ($cache) {
                delay(ms(1));
                $cache->set('a', 'fresh');
            });
            $cache->getOrCompute('a', static fn() => delay(sec(1)), ZERO_DURATION);
            Assert::false($writer->isDone);
            $cache->delete('a');
        });

        Assert::same($cache->get('a', 'missing'), 'missing');
    }

    public function computationMaySetAndDeleteItsKey(): void
    {
        $cache = new LocalCache();

        $value = timeout(sec(1), static fn() => $cache->getOrCompute('a', static function () use ($cache) {
            $cache->set('a', 'inner');
            $cache->delete('a');

            return 'outer';
        }));

        Assert::same($value, 'outer');
        Assert::same($cache->get('a'), 'outer');
    }

    public function waiterCancelledWhileWaitingLeavesOthersUnaffected(): void
    {
        $cache = new LocalCache();
        $compute = static function () {
            delay(sec(1));

            return 'first';
        };

        $results = async(static function (Group $group) use ($cache, $compute) {
            $first = $group->task(static fn() => $cache->getOrCompute('a', $compute));
            delay(ms(1));
            $cancelled = $group->task(static fn() => thrown(static fn() => timeout(
                limit: ms(500),
                body: static fn() => $cache->getOrCompute('a', static fn() => 'cancelled'),
            )));
            $third = $group->task(static fn() => $cache->getOrCompute('a', static fn() => 'third'));

            return [$first->await(), $cancelled->await()::class, $third->await()];
        });

        Assert::same($results, ['first', TimedOut::class, 'first']);
    }

    public function waiterComputesAfterFailureOfConcurrentComputation(): void
    {
        $cache = new LocalCache();

        [$failure, $value] = async(static function (Group $group) use ($cache) {
            $failed = $group->task(static fn() => thrown(static fn() => $cache->getOrCompute('a', static function () {
                delay(sec(1));

                throw new \RuntimeException('Failed to compute.');
            })));
            delay(ms(1));
            $waiter = $group->task(static fn() => $cache->getOrCompute('a', static fn() => 'waiter'));

            return [$failed->await(), $waiter->await()];
        });

        Assert::instanceOf($failure, \RuntimeException::class);
        Assert::same($value, 'waiter');
    }

    public function computationMayComputeOtherKeys(): void
    {
        $cache = new LocalCache();

        $value = $cache->getOrCompute('a', static fn() => ['a', $cache->getOrCompute('b', static fn() => 'b')]);

        Assert::same($value, ['a', 'b']);
        Assert::same($cache->get('b'), 'b');
    }

    public function resultOfComputationReplacesWhatItStoredUnderItsKey(): void
    {
        $cache = new LocalCache();

        $value = timeout(sec(1), static fn() => $cache->getOrCompute('a', static function () use ($cache) {
            $cache->getOrCompute('a', static fn() => 'inner');

            return 'outer';
        }));

        Assert::same($value, 'outer');
        Assert::same($cache->get('a'), 'outer');
    }

    public function childTaskWaitsForItsParentToFinishLoadingTheKey(): void
    {
        $cache = new LocalCache();

        $exception = thrown(static fn() => timeout(
            limit: sec(1),
            body: static fn() => $cache->getOrCompute('a', static fn() => async(static fn() => $cache->delete('a'))),
        ));

        Assert::instanceOf($exception, TimedOut::class);
    }

    public function deleteCancelledWhileWaitingIsNotApplied(): void
    {
        $cache = new LocalCache();

        $deleteFailure = async(static function (Group $group) use ($cache) {
            $group->task(static fn() => $cache->getOrCompute('a', static function () {
                delay(sec(1));

                return 'stale';
            }));
            $delete = $group->task(static function () use ($cache) {
                delay(ms(250));

                return thrown(static fn() => timeout(ms(500), static fn() => $cache->delete('a')));
            });

            return $delete->await();
        });

        Assert::instanceOf($deleteFailure, TimedOut::class);
        Assert::same($cache->get('a'), 'stale');
    }

    public function shieldedDeleteWinsOverCancellation(): void
    {
        $cache = new LocalCache();

        async(static function (Group $group) use ($cache) {
            $group->task(static fn() => $cache->getOrCompute('a', static function () {
                delay(sec(1));

                return 'stale';
            }));
            $group->task(static function () use ($cache) {
                delay(ms(250));
                thrown(static fn() => timeout(ms(500), static function () use ($cache) {
                    shield(static fn() => $cache->delete('a'));
                    delay(sec(10));
                }));
            });
        });

        Assert::same($cache->get('a', 'missing'), 'missing');
    }

    public function nonPositiveTtlStoresNothingAndCallersComputeInTurn(): void
    {
        $cache = new LocalCache();
        $computations = 0;
        $compute = static function () use (&$computations) {
            delay(sec(1));

            return ++$computations;
        };

        $start = now();
        async(static function (Group $group) use ($cache, $compute) {
            for ($i = 0; $i < 3; ++$i) {
                $group->task(static fn() => $cache->getOrCompute('a', $compute, ZERO_DURATION));
            }
        });
        $elapsed = now()->sub($start);

        Assert::same($computations, 3);
        Assert::equals($elapsed, sec(3));
        Assert::same($cache->get('a', 'missing'), 'missing');
    }
}
