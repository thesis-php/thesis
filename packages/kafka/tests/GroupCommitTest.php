<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Retry;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\TimedOut;
use Thesis\Kafka\Consumer\ConsumeMode;
use Thesis\Kafka\Exception\CommitRejected;
use Thesis\Kafka\Exception\ConsumerClosed;
use Thesis\Kafka\Exception\ProtocolError;
use Thesis\Kafka\Exception\RequestTimedOut;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\MemoryLog;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use function Thesis\Time\toSecFloat;

#[Retry(maxAttempts: 5, markFlaky: true)]
final readonly class GroupCommitTest
{
    /**
     * A short heartbeat interval makes a member hear of a rebalance soon.
     */
    private const int HEARTBEAT_MS = 300;

    #[Test]
    public function autocommitSkipsBatchInWork(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, partition: 0, count: 1);

            $groupId = $kafka->groupId();
            $first = $kafka->groupConsumer($topic, $groupId, autocommit: true, autocommitInterval: ms(200));

            foreach ($first->consume() as $batch) {
                Assert::same(self::values($batch), ['p0-0']);

                // The timer fires several times while the batch is in work.
                delay(ms(1200));

                break;
            }

            $first->close();

            Assert::same($kafka->committedOffset($groupId, $topic, 0), -1);

            $second = $kafka->groupConsumer($topic, $groupId);
            Assert::same(self::values($kafka->consume($second, count: 1)), ['p0-0']);
        });
    }

    #[Test]
    public function autocommitCommitsProcessedBatches(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, partition: 0, count: 2);

            $groupId = $kafka->groupId();
            $first = $kafka->groupConsumer($topic, $groupId, autocommit: true, autocommitInterval: ms(200));

            /** @var list<list<?string>> */
            $seen = [];

            foreach ($first->consume() as $batch) {
                $seen[] = self::values($batch);

                if (\count($seen) === 2) {
                    // The timer fires several times while the second batch is in work.
                    delay(ms(1200));

                    break;
                }
            }

            Assert::same($seen, [['p0-0'], ['p0-1']]);
            Assert::same($kafka->committedOffset($groupId, $topic, 0), 1);

            $first->close();

            Assert::same($kafka->committedOffset($groupId, $topic, 0), 1);

            $second = $kafka->groupConsumer($topic, $groupId);
            Assert::same(self::values($kafka->consume($second, count: 1)), ['p0-1']);
        });
    }

    #[Test]
    public function batchOfEndedGenerationIsNotCommitted(): void
    {
        Kafka::connect()->timeout(sec(30))->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(partitions: 2);
            $producer = $kafka->producer();
            self::produceBatches($producer, $topic, partition: 0, count: 1);
            self::produceBatches($producer, $topic, partition: 1, count: 1);

            $groupId = $kafka->groupId();
            $heartbeat = ms(self::HEARTBEAT_MS);

            // The timer does not fire in this test. Only the commits before the rejoin and at close() run.
            $first = $kafka->groupConsumer(
                $topic,
                $groupId,
                autocommit: true,
                autocommitInterval: sec(60),
                heartbeatInterval: $heartbeat,
            );

            $partition = null;

            // A poll ends on its own after the batches it has found, so it processes the last one. The polls
            // go on until the first batch comes.
            while ($partition === null) {
                foreach ($first->consume(ConsumeMode::Poll) as $batch) {
                    // A batch of the next generation that has come within the same poll stays unprocessed.
                    if ($partition !== null) {
                        break;
                    }

                    $partition = $batch[0]->partition;

                    // A rebalance ends the generation of this batch while it is in work.
                    $second = $kafka->groupConsumer($topic, $groupId, heartbeatInterval: $heartbeat);
                    Assert::count($kafka->consume($second, count: 1), 1);
                }
            }

            $first->close();

            // The partition of the batch can belong to either member now. Nobody committed it.
            Assert::same($kafka->committedOffset($groupId, $topic, $partition), -1);
        });
    }

    #[Test]
    public function closeCommitsProcessedBatch(): void
    {
        $log = new MemoryLog();

        Kafka::connect()->logger($log)->test(static function (Kafka $kafka) use ($log): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, partition: 0, count: 1);

            $groupId = $kafka->groupId();

            // The timer does not fire in this test. Only the commit at close() sends the batch.
            $consumer = $kafka->groupConsumer($topic, $groupId, autocommit: true, autocommitInterval: sec(60));
            Assert::same(self::values($kafka->consume($consumer, count: 1)), ['p0-0']);

            $consumer->close();

            Assert::same($kafka->committedOffset($groupId, $topic, 0), 1);
            // A normal close() tries no commit that fails.
            Assert::same($log->records('autocommit failed'), []);
        });
    }

    #[Test]
    public function commitUncommittedInsideLoop(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer();
            self::produceBatches($producer, $topic, partition: 0, count: 1);

            $groupId = $kafka->groupId();
            $first = $kafka->groupConsumer($topic, $groupId);

            foreach ($first->consume() as $batch) {
                Assert::same(self::values($batch), ['p0-0']);
                $first->commitUncommitted();

                break;
            }

            $first->close();

            Assert::same($kafka->committedOffset($groupId, $topic, 0), 1);

            $producer->produceSync(new Producer\Record(value: 'p0-1', topic: $topic, partition: 0));

            $second = $kafka->groupConsumer($topic, $groupId);
            Assert::same(self::values($kafka->consume($second, count: 1)), ['p0-1']);
        });
    }

    #[Test]
    public function commitUncommittedThrowsWhenBrokerIsLost(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->timeout(sec(30))->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, partition: 0, count: 1);

            $groupId = $kafka->groupId();

            // A long heartbeat interval: the group does not fail while the broker is lost.
            [$proxy, $consumer] = $kafka->proxiedGroupConsumer(
                $topic,
                requestTimeout: sec(1),
                sessionTimeout: sec(20),
                heartbeatInterval: sec(5),
                groupId: $groupId,
            );

            Assert::same(self::values($kafka->consume($consumer, count: 1)), ['p0-0']);

            $proxy->disconnect();

            Assert::instanceOf(thrown($consumer->commitUncommitted(...)), Exception::class);
            Assert::same($kafka->committedOffset($groupId, $topic, 0), -1);

            $proxy->reconnect();

            // The consumer is not closed, and the position is still there.
            $consumer->commitUncommitted();

            Assert::same($kafka->committedOffset($groupId, $topic, 0), 1);
        });
    }

    #[Test]
    public function commitTimeLimitThrowsRequestTimedOut(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->timeout(sec(30))->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, partition: 0, count: 1);

            $groupId = $kafka->groupId();

            // A long heartbeat interval: the group does not fail while the broker is silent.
            [$proxy, $consumer] = $kafka->proxiedGroupConsumer(
                $topic,
                requestTimeout: sec(1),
                sessionTimeout: sec(20),
                heartbeatInterval: sec(5),
                groupId: $groupId,
            );

            Assert::same(self::values($kafka->consume($consumer, count: 1)), ['p0-0']);

            $proxy->silence();

            $failure = thrown($consumer->commitUncommitted(...));

            Assert::instanceOf($failure, RequestTimedOut::class);
            Assert::instanceOf($failure->getPrevious(), TimedOut::class);

            $proxy->endSilence();

            $consumer->commitUncommitted();

            Assert::same($kafka->committedOffset($groupId, $topic, 0), 1);
        });
    }

    #[Test]
    public function commitDuringCloseThrowsConsumerClosed(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->timeout(sec(30))->test(static function (Kafka $kafka, Group $tasks): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, partition: 0, count: 1);

            $groupId = $kafka->groupId();

            [$proxy, $consumer] = $kafka->proxiedGroupConsumer(
                $topic,
                requestTimeout: sec(5),
                sessionTimeout: sec(2),
                heartbeatInterval: ms(self::HEARTBEAT_MS),
                groupId: $groupId,
            );

            Assert::same(self::values($kafka->consume($consumer, count: 1)), ['p0-0']);

            $proxy->silence();

            // A task that throws fails its group, so the task returns the failure.
            $commit = $tasks->task(static fn() => thrown($consumer->commitUncommitted(...)));

            // The commit waits for the silent coordinator now.
            delay(ms(500));
            $consumer->close();

            Assert::instanceOf($commit->await(), ConsumerClosed::class);
            Assert::same($kafka->committedOffset($groupId, $topic, 0), -1);
        });
    }

    #[Test]
    public function rejectedByBroker(): void
    {
        Kafka::connect()->timeout(sec(30))->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, partition: 0, count: 1);

            $groupId = $kafka->groupId();
            $rebalanceTimeout = sec(1);

            // The first member hears of the rebalance only with its next heartbeat, much later.
            $first = $kafka->groupConsumer(
                $topic,
                $groupId,
                rebalanceTimeout: $rebalanceTimeout,
                sessionTimeout: sec(30),
                heartbeatInterval: sec(25),
            );

            $records = $kafka->consume($first, count: 1);
            Assert::same(self::values($records), ['p0-0']);
            \assert($records !== []);

            $firstMembers = $kafka->groupMembers($groupId);
            Assert::count($firstMembers, 1);

            $second = $kafka->groupConsumer($topic, $groupId, rebalanceTimeout: $rebalanceTimeout);
            Assert::same(self::values($kafka->consume($second, count: 1)), ['p0-0']);

            $kafka
                ->poll(static fn() => $kafka->groupMembers($groupId))
                ->expecting('a group with the second member only')
                ->describedBy(static fn(array $members) => implode(', ', $members))
                ->until(static fn(array $members) => \count($members) === 1 && $members !== $firstMembers)
            ;

            $failure = thrown(static fn() => $first->commitRecords($records));

            Assert::instanceOf($failure, CommitRejected::class);
            Assert::same(array_map(\strval(...), $failure->partitions), ["{$topic}/0"]);
            Assert::instanceOf($failure->getPrevious(), ProtocolError::class);
            Assert::same($kafka->committedOffset($groupId, $topic, 0), -1);
        });
    }

    #[Test]
    public function notOwnedPartitionIsNotCommitted(): void
    {
        Kafka::connect()->timeout(sec(30))->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(partitions: 2);
            $producer = $kafka->producer();
            self::produceBatches($producer, $topic, partition: 0, count: 1);
            self::produceBatches($producer, $topic, partition: 1, count: 1);

            $groupId = $kafka->groupId();
            $heartbeat = ms(self::HEARTBEAT_MS);

            $first = $kafka->groupConsumer($topic, $groupId, heartbeatInterval: $heartbeat);
            $before = $kafka->consume($first, count: 2);
            Assert::same(self::partitions($before), [0, 1]);

            $second = $kafka->groupConsumer($topic, $groupId, heartbeatInterval: $heartbeat);
            $secondPartitions = self::partitions($kafka->consume($second, count: 1));
            Assert::count($secondPartitions, 1);

            $lost = $secondPartitions[0] ?? 0;
            $kept = $lost === 0 ? 1 : 0;

            // A record of the new generation: the first member knows its new assignment now.
            Assert::same(self::partitions($kafka->consume($first, count: 1)), [$kept]);

            $lostRecord = self::recordOf($before, $lost);
            $keptRecord = self::recordOf($before, $kept);

            $failure = thrown(static fn() => $first->commitRecords($lostRecord));

            Assert::instanceOf($failure, CommitRejected::class);
            Assert::same(array_map(\strval(...), $failure->partitions), ["{$topic}/{$lost}"]);
            Assert::same($failure->getPrevious(), null);

            $failure = thrown(static fn() => $first->commitRecords([$keptRecord, $lostRecord]));

            Assert::instanceOf($failure, CommitRejected::class);
            Assert::same(array_map(\strval(...), $failure->partitions), ["{$topic}/{$lost}"]);
            Assert::same($kafka->committedOffset($groupId, $topic, $lost), -1);
            Assert::same($kafka->committedOffset($groupId, $topic, $kept), -1);
        });
    }

    #[Test]
    public function commitBeforeFirstJoinIsRejected(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, partition: 0, count: 1);

            $reader = $kafka->groupConsumer($topic);
            $records = $kafka->consume($reader, count: 1);
            \assert($records !== []);

            $groupId = $kafka->groupId();
            $consumer = $kafka->groupConsumer($topic, $groupId);

            // Nothing is delivered before the first join, so there is nothing to commit.
            $consumer->commitUncommitted();

            $failure = thrown(static fn() => $consumer->commitRecords($records));

            Assert::instanceOf($failure, CommitRejected::class);
            Assert::same(array_map(\strval(...), $failure->partitions), ["{$topic}/0"]);
            Assert::same($kafka->committedOffset($groupId, $topic, 0), -1);
        });
    }

    #[Test]
    public function lostPartitionHasNoOldPosition(): void
    {
        $log = new MemoryLog();

        Kafka::connect()->logger($log)->timeout(sec(40))->test(static function (Kafka $kafka) use ($log): void {
            $topic = $kafka->topic(partitions: 2);
            $producer = $kafka->producer();
            self::produceBatches($producer, $topic, partition: 0, count: 1);
            self::produceBatches($producer, $topic, partition: 1, count: 1);

            $groupId = $kafka->groupId();
            $heartbeat = ms(self::HEARTBEAT_MS);

            // The first member reads offset 0 of both partitions and does not commit.
            $first = $kafka->groupConsumer($topic, $groupId, heartbeatInterval: $heartbeat);
            $before = $kafka->consume($first, count: 2);
            Assert::same(self::partitions($before), [0, 1]);

            $second = $kafka->groupConsumer($topic, $groupId, heartbeatInterval: $heartbeat);
            $secondPartitions = self::partitions($kafka->consume($second, count: 1));
            Assert::count($secondPartitions, 1);

            $moved = $secondPartitions[0] ?? 0;

            // The second member reads further, commits and leaves.
            self::produceBatches($producer, $topic, partition: $moved, count: 2, from: 1);
            Assert::same(self::values($kafka->consume($second, count: 2)), ["p{$moved}-1", "p{$moved}-2"]);
            $second->commitUncommitted();
            $second->close();

            Assert::same($kafka->committedOffset($groupId, $topic, $moved), 3);

            // The first member owns both partitions again: its second generation with both.
            $kafka
                ->poll(static fn() => self::startsWithBothPartitions($log, $topic))
                ->expecting('two generations of the first member with both partitions')
                ->until(static fn(int $count) => $count >= 2)
            ;

            $first->commitUncommitted();

            Assert::same($kafka->committedOffset($groupId, $topic, $moved), 3);

            $old = self::recordOf($before, $moved);
            $failure = thrown(static fn() => $first->commitRecords($old));
            Assert::same($kafka->committedOffset($groupId, $topic, $moved), 3);
            Assert::instanceOf($failure, CommitRejected::class);
            Assert::same(array_map(\strval(...), $failure->partitions), ["{$topic}/{$moved}"]);
            Assert::same($failure->getPrevious(), null);

            $kept = self::recordOf($before, 1 - $moved);
            $first->commitRecords($kept);
            Assert::same($kafka->committedOffset($groupId, $topic, $kept->partition), 1);

            self::produceBatches($producer, $topic, partition: $moved, count: 1, from: 3);

            foreach ($first->consume() as $batch) {
                if ($batch[0]->partition === $moved) {
                    $fresh = $batch[0];
                    Assert::same($fresh->offset, 3);
                    $failure = thrown(static fn() => $first->commitRecords([$old, $fresh]));
                    Assert::instanceOf($failure, CommitRejected::class);
                    Assert::same($kafka->committedOffset($groupId, $topic, $moved), 3);
                    $first->commitRecords($fresh);
                    break;
                }
            }

            Assert::same($kafka->committedOffset($groupId, $topic, $moved), 4);
        });
    }

    #[Test]
    public function closeWithAutocommitIsBounded(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->timeout(sec(40))->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            self::produceBatches($kafka->producer(), $topic, partition: 0, count: 1);

            [$proxy, $client] = $kafka->proxiedClient(requestTimeout: sec(3));

            // The timer does not fire in this test. Only the commit at close() sends the batch.
            $consumer = $kafka->groupConsumer(
                $topic,
                autocommit: true,
                autocommitInterval: sec(60),
                client: $client,
                sessionTimeout: sec(10),
                heartbeatInterval: ms(self::HEARTBEAT_MS),
            );

            Assert::same(self::values($kafka->consume($consumer, count: 1)), ['p0-0']);

            $proxy->silence();

            $started = now();
            $consumer->close();
            $elapsed = toSecFloat(now()->sub($started));

            // One request timeout (3 s) for the commit and one for the leave.
            Assert::true($elapsed < 8.0, \sprintf('close() took %.1f s.', $elapsed));
        });
    }

    /**
     * @param non-empty-string $topic
     * @param non-negative-int $partition
     * @param positive-int $count
     * @param non-negative-int $from
     */
    private static function produceBatches(
        Producer $producer,
        string $topic,
        int $partition,
        int $count,
        int $from = 0,
    ): void {
        // One produce call makes one record batch.
        for ($i = $from; $i < $from + $count; ++$i) {
            $producer->produceSync(new Producer\Record(value: "p{$partition}-{$i}", topic: $topic, partition: $partition));
        }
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
     * @return list<non-negative-int>
     */
    private static function partitions(array $records): array
    {
        $partitions = array_values(array_unique(array_map(
            static fn(Consumer\Record $record) => $record->partition,
            $records,
        )));
        sort($partitions);

        return $partitions;
    }

    /**
     * @param list<Consumer\Record> $records
     */
    private static function recordOf(array $records, int $partition): Consumer\Record
    {
        foreach ($records as $record) {
            if ($record->partition === $partition) {
                return $record;
            }
        }

        Assert::fail("No record of partition {$partition}.");
    }

    /**
     * @return int how many generations started with both partitions of the topic
     */
    private static function startsWithBothPartitions(MemoryLog $log, string $topic): int
    {
        $count = 0;

        foreach ($log->records('group started') as $record) {
            $offsets = json_encode($record->context['offsets'] ?? [], JSON_THROW_ON_ERROR);

            if (str_contains($offsets, "{$topic}\\/0") && str_contains($offsets, "{$topic}\\/1")) {
                ++$count;
            }
        }

        return $count;
    }
}
