<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Retry;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\MemoryLog;
use function Thesis\Time\sec;

#[Retry(maxAttempts: 5, markFlaky: true)]
final readonly class GroupConsumerTest
{
    #[Test]
    public function oneConsumerReadsEveryPartition(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(partitions: 2);
            $producer = $kafka->producer();

            $producer->produceSync([
                new Producer\Record(value: 'p0-0', topic: $topic, partition: 0),
                new Producer\Record(value: 'p0-1', topic: $topic, partition: 0),
                new Producer\Record(value: 'p1-0', topic: $topic, partition: 1),
                new Producer\Record(value: 'p1-1', topic: $topic, partition: 1),
            ]);

            $consumer = $kafka->groupConsumer($topic);

            $records = $kafka->consume($consumer, count: 4);

            Assert::count($records, 4);
            Assert::same(
                self::sort($records, static fn(Consumer\Record $record) => $record->value),
                ['p0-0', 'p0-1', 'p1-0', 'p1-1'],
            );

            Assert::same(
                self::sort($records, static fn(Consumer\Record $record) => $record->partition),
                [0, 1],
            );
        });
    }

    #[Test]
    public function readAfterCommit(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer();

            $producer->produceSync([
                new Producer\Record(value: 'r0', topic: $topic, partition: 0),
                new Producer\Record(value: 'r1', topic: $topic, partition: 0),
                new Producer\Record(value: 'r2', topic: $topic, partition: 0),
                new Producer\Record(value: 'r3', topic: $topic, partition: 0),
            ]);

            $groupId = $kafka->groupId();

            $first = $kafka->groupConsumer($topic, $groupId);
            $consumed = $kafka->consume($first, count: 2);

            $processed = \array_slice($consumed, 0, 2);
            \assert(\count($processed) === 2);

            Assert::same($processed[0]->value, 'r0');
            Assert::same($processed[1]->value, 'r1');

            $first->commitRecords($processed);
            $first->close();

            $second = $kafka->groupConsumer($topic, $groupId);
            $resumed = $kafka->consume($second, count: 2);

            $prefix = \array_slice($resumed, 0, 2);
            \assert(\count($prefix) === 2);

            Assert::same($prefix[0]->value, 'r2');
            Assert::same($prefix[1]->value, 'r3');
            Assert::same($prefix[0]->offset, 2);
            Assert::same($prefix[1]->offset, 3);

            $values = array_map(static fn(Consumer\Record $record) => $record->value, $resumed);
            Assert::false(\in_array('r0', $values, true));
            Assert::false(\in_array('r1', $values, true));
        });
    }

    #[Test]
    public function commitUncommitted(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer();

            $producer->produceSync([
                new Producer\Record(value: 'r0', topic: $topic, partition: 0),
                new Producer\Record(value: 'r1', topic: $topic, partition: 0),
            ]);

            $groupId = $kafka->groupId();

            $first = $kafka->groupConsumer($topic, $groupId);
            $consumed = $kafka->consume($first, count: 2);

            $processed = \array_slice($consumed, 0, 2);
            \assert(\count($processed) === 2);

            Assert::same($processed[0]->value, 'r0');
            Assert::same($processed[1]->value, 'r1');

            $first->commitUncommitted();
            $first->close();

            $producer->produceSync([
                new Producer\Record(value: 'r2', topic: $topic, partition: 0),
                new Producer\Record(value: 'r3', topic: $topic, partition: 0),
            ]);

            $second = $kafka->groupConsumer($topic, $groupId);
            $resumed = $kafka->consume($second, count: 2);

            $prefix = \array_slice($resumed, 0, 2);
            \assert(\count($prefix) === 2);

            Assert::same($prefix[0]->value, 'r2');
            Assert::same($prefix[1]->value, 'r3');
            Assert::same($prefix[0]->offset, 2);
            Assert::same($prefix[1]->offset, 3);

            $values = array_map(static fn(Consumer\Record $record) => $record->value, $resumed);
            Assert::false(\in_array('r0', $values, true));
            Assert::false(\in_array('r1', $values, true));
        });
    }

    #[Test]
    public function autocommit(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer();

            $producer->produceSync([
                new Producer\Record(value: 'r0', topic: $topic, partition: 0),
                new Producer\Record(value: 'r1', topic: $topic, partition: 0),
            ]);

            $groupId = $kafka->groupId();

            $first = $kafka->groupConsumer(
                $topic,
                $groupId,
                autocommit: true,
                autocommitInterval: sec(1),
            );

            $consumed = $kafka->consume($first, count: 2);
            \assert(\count($consumed) === 2);

            Assert::same($consumed[0]->value, 'r0');
            Assert::same($consumed[1]->value, 'r1');

            // The timer commits the processed records, before close() would commit them.
            $kafka
                ->poll(static fn() => $kafka->committedOffset($groupId, $topic, 0))
                ->expecting('offset 2 committed by the timer')
                ->within(sec(3))
                ->describedBy(static fn(int $offset) => "offset {$offset}")
                ->until(static fn(int $offset) => $offset === 2)
            ;
            $first->close();

            $producer->produceSync([
                new Producer\Record(value: 'r2', topic: $topic, partition: 0),
                new Producer\Record(value: 'r3', topic: $topic, partition: 0),
            ]);

            $second = $kafka->groupConsumer($topic, $groupId);
            $resumed = $kafka->consume($second, count: 2);

            $prefix = \array_slice($resumed, 0, 2);
            \assert(\count($prefix) === 2);

            Assert::same($prefix[0]->value, 'r2');
            Assert::same($prefix[1]->value, 'r3');
            Assert::same($prefix[0]->offset, 2);
            Assert::same($prefix[1]->offset, 3);

            $values = array_map(static fn(Consumer\Record $record) => $record->value, $resumed);
            Assert::false(\in_array('r0', $values, true));
            Assert::false(\in_array('r1', $values, true));
        });
    }

    #[Test]
    public function twoMembersEachOwnOnePartition(): void
    {
        $log = new MemoryLog();

        Kafka::connect()->logger($log)->test(static function (Kafka $kafka, Group $tasks) use ($log): void {
            $topic = $kafka->topic(partitions: 2);
            $groupId = $kafka->groupId();

            $first = $kafka->groupConsumer($topic, $groupId);
            $second = $kafka->groupConsumer($topic, $groupId);

            $firstTask = $tasks->task(static fn() => $kafka->consume($first, count: 2));
            $secondTask = $tasks->task(static fn() => $kafka->consume($second, count: 2));

            // A member that is alone in the group reads both partitions. Records produced
            // before the rebalance could reach both members.
            $kafka
                ->poll(static fn() => self::startedGenerations($log))
                ->expecting('a generation that both members started')
                ->describedBy(static fn(array $starts) => json_encode($starts, JSON_THROW_ON_ERROR))
                ->until(static fn(array $starts) => \in_array(2, $starts, true))
            ;

            $producer = $kafka->producer();
            $producer->produceSync([
                new Producer\Record(value: 'p0-0', topic: $topic, partition: 0),
                new Producer\Record(value: 'p0-1', topic: $topic, partition: 0),
                new Producer\Record(value: 'p1-0', topic: $topic, partition: 1),
                new Producer\Record(value: 'p1-1', topic: $topic, partition: 1),
            ]);

            $recordsA = $firstTask->await();
            $recordsB = $secondTask->await();

            $partitionsA = self::sort($recordsA, static fn(Consumer\Record $record) => $record->partition);
            \assert(\count($partitionsA) === 1);

            $partitionsB = self::sort($recordsB, static fn(Consumer\Record $record) => $record->partition);
            \assert(\count($partitionsB) === 1);

            // Each member owns exactly one, distinct partition, and together they cover
            // every produced record.
            Assert::count($partitionsA, 1);
            Assert::count($partitionsB, 1);
            Assert::notSame($partitionsA[0], $partitionsB[0]);
            Assert::same(
                self::sort(
                    [...$recordsA, ...$recordsB],
                    static fn(Consumer\Record $record) => $record->value,
                ),
                ['p0-0', 'p0-1', 'p1-0', 'p1-1'],
            );
        });
    }

    /**
     * @return array<int, int> how many members started each generation
     */
    private static function startedGenerations(MemoryLog $log): array
    {
        $starts = [];

        foreach ($log->records('group started') as $record) {
            $generation = $record->context['generationId'] ?? null;

            if (\is_int($generation)) {
                $starts[$generation] = ($starts[$generation] ?? 0) + 1;
            }
        }

        return $starts;
    }

    /**
     * @template T of int|string|null
     * @param list<Consumer\Record> $records
     * @param callable(Consumer\Record): T $map
     * @return list<T>
     */
    private static function sort(array $records, callable $map): array
    {
        $values = array_values(array_unique(array_map(
            $map,
            $records,
        )));

        sort($values);

        return $values;
    }
}
