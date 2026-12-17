<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Psr\Log\LogLevel;
use Testo\Assert;
use Testo\Test;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\Task;
use Thesis\Async\TaskCancelled;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\MemoryLog;
use Time\Duration;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use function Thesis\Time\toSecFloat;

final readonly class GroupCloseAndRebalanceTest
{
    /**
     * A short heartbeat interval makes a member hear of a rebalance soon.
     */
    private const int HEARTBEAT_MS = 300;

    /**
     * A fetch that is cancelled at a rebalance still holds its connection on
     * the broker until its wait ends. A short wait keeps the next fetch fast.
     */
    private const int MAX_WAIT_MS = 300;

    #[Test]
    public function closeWithFullBufferReturns(): void
    {
        Kafka::connect()->timeout(sec(10))->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, partition: 0, count: 20);

            $consumer = $kafka->groupConsumer($topic);
            $records = $kafka->consume($consumer, count: 1);

            Assert::same(self::values($records), ['p0-0']);

            // Gives the session time to fill the buffer with the other batches.
            delay(ms(200));

            $elapsed = self::measure($consumer->close(...));

            Assert::true($elapsed < 5.0, \sprintf('close() took %.1f s.', $elapsed));
        });
    }

    #[Test]
    public function closeFromHandlerReturns(): void
    {
        Kafka::connect()->timeout(sec(10))->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, partition: 0, count: 20);

            /** @var list<list<?string>> */
            $seen = [];

            $subscription = $kafka->subscribe(
                $topic,
                static function (array $records, ConsumerSession $session) use (&$seen): void {
                    $seen[] = self::values($records);

                    // Gives the session time to fill the buffer with the other batches.
                    delay(ms(200));
                    $session->close();
                },
                $kafka->groupConfig(),
            );

            $elapsed = self::measure($subscription->join(...));

            Assert::true($elapsed < 10.0, \sprintf('join() took %.1f s.', $elapsed));
            // The batches in the buffer are not given to the handler after close().
            Assert::same($seen, [['p0-0']]);
        });
    }

    #[Test]
    public function noRecordsOfRevokedPartitionAfterRebalance(): void
    {
        Kafka::connect()->timeout(sec(15))->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(partitions: 2);
            $producer = $kafka->producer();

            // Six batches and a buffer of four: whatever the order of the batches,
            // the buffer of the first member holds batches of both partitions.
            self::produceBatches($producer, $topic, partition: 0, count: 3);
            self::produceBatches($producer, $topic, partition: 1, count: 3);

            $groupId = $kafka->groupId();
            $heartbeat = ms(self::HEARTBEAT_MS);
            $maxWait = ms(self::MAX_WAIT_MS);
            $rebalanceTimeout = sec(2);

            $first = $kafka->groupConsumer(
                $topic,
                $groupId,
                rebalanceTimeout: $rebalanceTimeout,
                heartbeatInterval: $heartbeat,
                maxWait: $maxWait,
            );
            Assert::count($kafka->consume($first, count: 1), 1);

            // The first member reads nothing now. The second member joins and gets
            // one partition. It reads it only after the first member has rejoined.
            $second = $kafka->groupConsumer(
                $topic,
                $groupId,
                rebalanceTimeout: $rebalanceTimeout,
                heartbeatInterval: $heartbeat,
                maxWait: $maxWait,
            );
            $secondRecords = $kafka->consume($second, count: 3);
            $secondPartitions = self::partitions($secondRecords);

            Assert::count($secondPartitions, 1);

            $firstRecords = $kafka->consume($first, count: 3);
            $firstPartitions = self::partitions($firstRecords);

            Assert::same(
                array_values(array_intersect($firstPartitions, $secondPartitions)),
                [],
                \sprintf(
                    'The first member got %s after partition %d moved.',
                    implode(', ', self::values($firstRecords)),
                    $secondPartitions[0] ?? -1,
                ),
            );
            Assert::count($firstPartitions, 1);

            $partition = $firstPartitions[0] ?? -1;
            Assert::same(self::values($firstRecords), ["p{$partition}-0", "p{$partition}-1", "p{$partition}-2"]);
        });
    }

    #[Test]
    public function rebalanceDeliversNoBufferedDuplicates(): void
    {
        Kafka::connect()->timeout(sec(15))->test(static function (Kafka $kafka, Group $tasks): void {
            $topic = $kafka->topic(partitions: 2);
            $producer = $kafka->producer();

            self::produceBatches($producer, $topic, partition: 0, count: 20);
            self::produceBatches($producer, $topic, partition: 1, count: 20);

            $groupId = $kafka->groupId();
            $heartbeat = ms(self::HEARTBEAT_MS);
            $maxWait = ms(self::MAX_WAIT_MS);

            /** @var list<?string> */
            $first = [];
            /** @var list<?string> */
            $second = [];

            // A member reads until the test cancels its task.
            /** @param \Closure(?string): void $processed */
            $process = static function (Consumer $consumer, Duration $pause, \Closure $processed): void {
                foreach ($consumer->consume() as $batch) {
                    foreach ($batch as $record) {
                        $processed($record->value);
                    }

                    $consumer->commitRecords($batch);
                    delay($pause);
                }
            };

            // The first member is slow, so its buffer is full when the second member joins.
            $firstConsumer = $kafka->groupConsumer($topic, $groupId, heartbeatInterval: $heartbeat, maxWait: $maxWait);
            $processedByFirst = static function (?string $value) use (&$first): void {
                $first[] = $value;
            };
            $firstReader = $tasks->task(static fn() => $process($firstConsumer, ms(50), $processedByFirst));

            $kafka
                ->poll(static function () use (&$first): bool {
                    return \count($first) >= 5;
                })
                ->expecting('5 records processed by the first member')
                ->until(static fn(bool $done) => $done)
            ;

            $secondConsumer = $kafka->groupConsumer($topic, $groupId, heartbeatInterval: $heartbeat, maxWait: $maxWait);
            $processedBySecond = static function (?string $value) use (&$second): void {
                $second[] = $value;
            };
            $secondReader = $tasks->task(static fn() => $process($secondConsumer, ms(0), $processedBySecond));

            $kafka
                ->poll(static function () use (&$first, &$second): int {
                    return \count(array_unique([...$first, ...$second]));
                })
                ->expecting('40 different records processed')
                ->until(static fn(int $count) => $count >= 40)
            ;

            // The test has seen every record. A reader that has failed, for example on a commit, fails it here.
            self::stop($firstReader);
            self::stop($secondReader);

            $all = [...$first, ...$second];
            $duplicates = array_keys(array_filter(
                array_count_values(array_map(\strval(...), $all)),
                static fn(int $count) => $count > 1,
            ));

            Assert::same($duplicates, [], \sprintf('Processed twice: %s.', implode(', ', $duplicates)));
            Assert::count($all, 40);
            Assert::true($second !== [], 'The second member processed nothing.');
        });
    }

    #[Test]
    public function slowHandlerKeepsItsMembership(): void
    {
        $log = new MemoryLog();

        Kafka::connect()->logger($log)->timeout(sec(15))->test(static function (Kafka $kafka) use ($log): void {
            $topic = $kafka->topic(partitions: 2);
            $producer = $kafka->producer();

            self::produceBatches($producer, $topic, partition: 0, count: 5);
            self::produceBatches($producer, $topic, partition: 1, count: 5);

            $groupId = $kafka->groupId();
            // The handler (3 s) is much slower than the heartbeat interval and the rebalance timeout.
            $heartbeat = ms(self::HEARTBEAT_MS);
            $maxWait = ms(self::MAX_WAIT_MS);
            $rebalanceTimeout = ms(1500);
            /** @var Deferred<null> */
            $busy = new Deferred();
            $calls = 0;

            $kafka->subscribe(
                $topic,
                static function () use (&$calls, $busy): void {
                    ++$calls;

                    if ($calls === 1) {
                        $busy->complete(null);
                        delay(sec(3));
                    }
                },
                $kafka->groupConfig(
                    $groupId,
                    rebalanceTimeout: $rebalanceTimeout,
                    heartbeatInterval: $heartbeat,
                    maxWait: $maxWait,
                ),
            );

            $busy->await();

            $second = $kafka->groupConsumer(
                $topic,
                $groupId,
                rebalanceTimeout: $rebalanceTimeout,
                heartbeatInterval: $heartbeat,
                maxWait: $maxWait,
            );
            Assert::count($kafka->consume($second, count: 1), 1);

            $joins = self::waitForBothJoined($kafka, $log);

            $kafka
                ->poll(static function () use (&$calls): bool {
                    return $calls >= 2;
                })
                ->expecting('the handler called again after the slow batch')
                ->until(static fn(bool $done) => $done)
            ;

            $firstMember = $joins[1][0] ?? null;
            $both = array_first(array_filter($joins, static fn(array $members) => \count($members) === 2)) ?? [];

            Assert::true($firstMember !== null, 'The first member did not join.');
            Assert::true(
                \in_array($firstMember, $both, true),
                \sprintf(
                    'The slow member %s was removed. Members joined: %s.',
                    $firstMember,
                    json_encode($joins, JSON_THROW_ON_ERROR),
                ),
            );
        });
    }

    #[Test]
    public function closeWhenCoordinatorDoesNotAnswer(): void
    {
        $log = new MemoryLog();

        Kafka::connect(Kafka::PROXIED_BROKER)->logger($log)->timeout(sec(15))->test(static function (Kafka $kafka) use (
            $log,
        ): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, partition: 0, count: 1);

            // The request timeout of the client stays 30 s. The session timeout is shorter.
            [$proxy, $consumer] = $kafka->proxiedGroupConsumer(
                $topic,
                sessionTimeout: sec(2),
                heartbeatInterval: ms(self::HEARTBEAT_MS),
            );

            Assert::same(self::values($kafka->consume($consumer, count: 1)), ['p0-0']);

            // Every connection of the client is open now and goes through the proxy.
            $proxy->stall();

            $elapsed = self::measure($consumer->close(...));

            // The session timeout (2 s) is the limit of the leave.
            Assert::true($elapsed < 5.0, \sprintf('close() took %.1f s.', $elapsed));
            Assert::count($log->records('leave group failed', LogLevel::WARNING), 1);
        });
    }

    #[Test]
    public function silentCoordinatorConnectionDoesNotBlockHeartbeat(): void
    {
        $log = new MemoryLog();

        Kafka::connect(Kafka::PROXIED_BROKER)->logger($log)->timeout(sec(15))->test(static function (Kafka $kafka) use (
            $log,
        ): void {
            $topic = $kafka->topic(partitions: 2);
            self::produceBatches($kafka->producer(), $topic, partition: 0, count: 1);

            [$proxy, $client] = $kafka->proxiedClient(requestTimeout: sec(1));
            $groupId = $kafka->groupId();
            // Short timeouts make a JoinGroup on the silent connection end sooner.
            $rebalanceTimeout = sec(1);
            $sessionTimeout = sec(3);
            $heartbeat = ms(self::HEARTBEAT_MS);
            $first = $kafka->groupConsumer(
                $topic,
                $groupId,
                client: $client,
                rebalanceTimeout: $rebalanceTimeout,
                sessionTimeout: $sessionTimeout,
                heartbeatInterval: $heartbeat,
            );

            Assert::same(self::values($kafka->consume($first, count: 1)), ['p0-0']);

            // The open connections stay open and never answer. New connections work.
            $proxy->stall();

            // The log of a silent connection does not name the request. Without commits the heartbeat is
            // the only request to the coordinator now, and its time limit (1 s) ends first: a fetch has 5 s
            // of maxWait more. A coordinator request that has run out of time invalidates the coordinator.
            $kafka
                ->poll(static fn() => [
                    \count($log->records('connection does not answer, closing it')),
                    \count($log->records('group coordinator invalidated')),
                ])
                ->expecting('a heartbeat that ran out of time')
                ->describedBy(static fn(array $counts) => json_encode($counts, JSON_THROW_ON_ERROR))
                ->until(static fn(array $counts) => $counts[0] > 0 && $counts[1] > 0)
            ;

            // The second member joins directly. The first member hears of the rebalance only
            // when its heartbeat works again. Its JoinGroup can go to the silent connection
            // of the first join, so it may come back with a new member id.
            $second = $kafka->groupConsumer(
                $topic,
                $groupId,
                rebalanceTimeout: $rebalanceTimeout,
                sessionTimeout: $sessionTimeout,
                heartbeatInterval: $heartbeat,
            );
            $kafka->consume($second, count: 1);

            $joins = self::waitForBothJoined($kafka, $log);
            $both = array_first(array_filter($joins, static fn(array $members) => \count($members) === 2)) ?? [];

            Assert::count(array_unique($both), 2);
        });
    }

    /**
     * @param non-empty-string $topic
     * @param non-negative-int $partition
     * @param positive-int $count
     */
    private static function produceBatches(Producer $producer, string $topic, int $partition, int $count): void
    {
        // One produce call makes one record batch.
        for ($i = 0; $i < $count; ++$i) {
            $producer->produceSync(new Producer\Record(value: "p{$partition}-{$i}", topic: $topic, partition: $partition));
        }
    }

    /**
     * @param \Closure(): void $step
     * @return float seconds
     */
    private static function measure(\Closure $step): float
    {
        $started = now();
        $step();

        return toSecFloat(now()->sub($started));
    }

    /**
     * Cancels the task of a reader that reads until it is cancelled.
     *
     * @param Task<void> $reader
     */
    private static function stop(Task $reader): void
    {
        $reader->cancel();

        Assert::instanceOf(thrown($reader->await(...)), TaskCancelled::class);
    }

    /**
     * @param list<Consumer\Record> $records
     * @return list<?string>
     */
    private static function values(array $records): array
    {
        return array_map(static fn(Consumer\Record $record) => $record->value, $records);
    }

    /**
     * @param list<Consumer\Record> $records
     * @return list<int>
     */
    private static function partitions(array $records): array
    {
        return array_values(array_unique(array_map(
            static fn(Consumer\Record $record) => $record->partition,
            $records,
        )));
    }

    /**
     * @return array<int, list<string>> the member ids that joined each generation
     */
    private static function waitForBothJoined(Kafka $kafka, MemoryLog $log): array
    {
        return $kafka
            ->poll(static fn() => self::joins($log))
            ->expecting('a generation that both members joined')
            ->describedBy(static fn(array $joins) => json_encode($joins, JSON_THROW_ON_ERROR))
            ->until(static fn(array $joins) => array_filter(
                $joins,
                static fn(array $members) => \count($members) === 2,
            ) !== [])
        ;
    }

    /**
     * @return array<int, list<string>> the member ids that joined each generation
     */
    private static function joins(MemoryLog $log): array
    {
        $joins = [];

        foreach ($log->records('joined group') as $record) {
            $generation = $record->context['generationId'] ?? null;
            $member = $record->context['memberId'] ?? null;

            if (\is_int($generation) && \is_string($member)) {
                $joins[$generation][] = $member;
            }
        }

        return $joins;
    }
}
