<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Testo\Assert;
use Thesis\Async\Group;
use Thesis\Async\TimedOut;
use function Thesis\Async\async;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Cache\Tests\thrown;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

/**
 * Local coordination guarantees shared by the in-process cache and the decorator.
 */
abstract class LocalLoadingContract extends CacheContract
{
    /**
     * @return LoadingCache<mixed>
     */
    abstract protected function createLoadingCache(): LoadingCache;

    final public function callbackReceivesTheOriginalStringKey(): void
    {
        $cache = $this->createLoadingCache();

        $value = $cache->getOrCompute('42', static fn(string $key) => "value of {$key}");

        Assert::same($value, 'value of 42');
        Assert::same($cache->get('42'), $value);
    }

    final public function readersSeeAnIntermediateWriteWithoutWaitingForTheLoad(): void
    {
        $cache = $this->createLoadingCache();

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

    final public function storesWithTtl(): void
    {
        $cache = $this->createLoadingCache();

        $cache->getOrCompute('a', static fn() => 1, sec(10));
        $beforeExpiry = $cache->get('a');
        delay(sec(10));

        Assert::same($beforeExpiry, 1);
        Assert::null($cache->get('a'));
    }

    final public function hitDoesNotCompute(): void
    {
        $cache = $this->createLoadingCache();
        $cache->set('a', 'stored');

        $value = $cache->getOrCompute('a', static fn() => Assert::fail('Computed on a hit.'));

        Assert::same($value, 'stored');
    }

    final public function storedNullIsHit(): void
    {
        $cache = $this->createLoadingCache();
        $cache->set('a', null);

        $value = $cache->getOrCompute('a', static fn() => Assert::fail('Computed on a hit.'));

        Assert::null($value);
    }

    final public function concurrentCallersOfKeyComputeOnce(): void
    {
        $cache = $this->createLoadingCache();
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

    final public function keysComputeConcurrently(): void
    {
        $cache = $this->createLoadingCache();

        $start = now();
        async(static function (Group $group) use ($cache) {
            foreach (['a', 'b'] as $key) {
                $group->task(static fn() => $cache->getOrCompute($key, static fn() => delay(sec(1))));
            }
        });
        $elapsed = now()->sub($start);

        Assert::equals($elapsed, sec(1));
    }

    final public function failureStoresNothingAndNextCallerComputes(): void
    {
        $cache = $this->createLoadingCache();
        $failure = new \RuntimeException('Failed to compute.');

        $exception = thrown(static fn() => $cache->getOrCompute('a', static fn() => throw $failure));
        $missing = $cache->get('a', 'missing');
        $value = $cache->getOrCompute('a', static fn() => 'computed');

        Assert::same($exception, $failure);
        Assert::same($missing, 'missing');
        Assert::same($value, 'computed');
    }

    final public function cancelledComputationLetsNextWaiterCompute(): void
    {
        $cache = $this->createLoadingCache();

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

    final public function shieldedComputationCanFillTheCacheAfterItsDeadline(): void
    {
        $cache = $this->createLoadingCache();
        $compute = static fn() => shield(static function () {
            delay(sec(2));

            return 'loaded';
        });

        $failure = thrown(static fn() => timeout(sec(1), static fn() => $cache->getOrCompute('a', $compute)));

        Assert::instanceOf($failure, TimedOut::class);
        Assert::same($cache->get('a'), 'loaded');
    }

    final public function deleteWaitsForComputationAndWins(): void
    {
        $cache = $this->createLoadingCache();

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

    final public function setWaitsForComputationAndWins(): void
    {
        $cache = $this->createLoadingCache();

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

    final public function aNewMissCannotOvertakeAWaitingWriter(): void
    {
        $cache = $this->createLoadingCache();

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

    final public function deleteCannotOvertakeAWaitingWriter(): void
    {
        $cache = $this->createLoadingCache();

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

    final public function computationMaySetAndDeleteItsKey(): void
    {
        $cache = $this->createLoadingCache();

        $value = timeout(sec(1), static fn() => $cache->getOrCompute('a', static function () use ($cache) {
            $cache->set('a', 'inner');
            $cache->delete('a');

            return 'outer';
        }));

        Assert::same($value, 'outer');
        Assert::same($cache->get('a'), 'outer');
    }

    final public function waiterCancelledWhileWaitingLeavesOthersUnaffected(): void
    {
        $cache = $this->createLoadingCache();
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

    final public function waiterComputesAfterFailureOfConcurrentComputation(): void
    {
        $cache = $this->createLoadingCache();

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

    final public function computationMayComputeOtherKeys(): void
    {
        $cache = $this->createLoadingCache();

        $value = $cache->getOrCompute('a', static fn() => ['a', $cache->getOrCompute('b', static fn() => 'b')]);

        Assert::same($value, ['a', 'b']);
        Assert::same($cache->get('b'), 'b');
    }

    final public function resultOfComputationReplacesWhatItStoredUnderItsKey(): void
    {
        $cache = $this->createLoadingCache();

        $value = timeout(sec(1), static fn() => $cache->getOrCompute('a', static function () use ($cache) {
            $cache->getOrCompute('a', static fn() => 'inner');

            return 'outer';
        }));

        Assert::same($value, 'outer');
        Assert::same($cache->get('a'), 'outer');
    }

    final public function childTaskWaitsForItsParentToFinishLoadingTheKey(): void
    {
        $cache = $this->createLoadingCache();

        $exception = thrown(static fn() => timeout(
            limit: sec(1),
            body: static fn() => $cache->getOrCompute('a', static fn() => async(static fn() => $cache->delete('a'))),
        ));

        Assert::instanceOf($exception, TimedOut::class);
    }

    final public function deleteCancelledWhileWaitingIsNotApplied(): void
    {
        $cache = $this->createLoadingCache();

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

    final public function shieldedDeleteWinsOverCancellation(): void
    {
        $cache = $this->createLoadingCache();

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

    final public function nonPositiveTtlStoresNothingAndCallersComputeInTurn(): void
    {
        $cache = $this->createLoadingCache();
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
