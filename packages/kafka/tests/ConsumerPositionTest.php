<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Data\DataSet;
use Testo\Test;
use Thesis\Kafka\Consumer\Partition;
use Thesis\Kafka\Exception\ConsumerClosed;
use Thesis\Kafka\Exception\CorruptRecordBatch;
use Thesis\Kafka\Exception\DecompressedSizeExceeded;
use Thesis\Kafka\Exception\InvalidConfiguration;
use Thesis\Kafka\Exception\UnknownPartition;
use Thesis\Kafka\Producer\Record;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\Setup;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

final readonly class ConsumerPositionTest
{
    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function findsFirstOffsetAtOrAfterTimestamp(Setup $setup): void
    {
        $setup->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $partition = new TopicPartition($topic, 0);
            $time = new \DateTimeImmutable('2026-01-01 12:00:00.123+03:00');
            $timestamp = (int) $time->format('Uv');
            \assert($timestamp >= 0);
            $kafka->producer()->produceSync([
                new Record('first', topic: $topic, timestamp: $timestamp),
                new Record('second', topic: $topic, timestamp: $timestamp + 10),
            ]);

            foreach ([$kafka->directConsumer($topic), $kafka->groupConsumer($topic)] as $consumer) {
                Assert::same($consumer->offsetForTime($partition, $time), 0);
                Assert::same($consumer->offsetForTime($partition, $time->modify('+1 microsecond')), 1);
                Assert::same($consumer->offsetForTime($partition, $time->modify('+1 millisecond')), 1);
                Assert::null($consumer->offsetForTime($partition, $time->modify('+11 milliseconds')));
                Assert::same(array_column($kafka->consume($consumer, count: 2), 'offset'), [0, 1]);
            }
        });
    }

    #[Test]
    public function selectsPartitionsAndStartingOffsets(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $first = $kafka->topic(partitions: 2);
            $second = $kafka->topic();
            $kafka->producer()->produceSync([
                new Record('ignored', topic: $first, partition: 0),
                new Record('old', topic: $first, partition: 1),
                new Record('new', topic: $first, partition: 1),
                new Record('other', topic: $second),
            ]);

            $consumer = $kafka->client->createPartitionConsumer([
                new Partition($first, 1, offset: 1),
                new Partition($second, 0),
            ]);
            $values = array_column($kafka->consume($consumer, count: 2), 'value');
            sort($values);
            Assert::same($values, ['new', 'other']);
            $failure = thrown(static fn() => $consumer->seek(new TopicPartition($first, 0), 0));
            Assert::instanceOf($failure, UnknownPartition::class);
        });
    }

    #[Test]
    public function seeksBeforeStartingAndInsideCallback(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $tp = new TopicPartition($topic, 0);
            $producer = $kafka->producer(new Producer\Config(defaultTopic: $topic));
            $producer->produceSync(new Record('a'));
            $producer->produceSync(new Record('b'));
            $producer->produceSync(new Record('c'));

            $consumer = $kafka->directConsumer($topic);
            $consumer->seek($tp, 2);
            Assert::same(array_column($kafka->consume($consumer, count: 1), 'value'), ['c']);

            $seen = [];
            $subscription = $kafka->subscribe(
                $topic,
                static function (array $batch, ConsumerSession $session) use ($tp, &$seen): void {
                    $seen[] = $batch[0]->value;

                    if (\count($seen) === 1) {
                        $session->seek($tp, 2);
                    } else {
                        $session->close();
                    }
                },
            );
            $subscription->await();
            Assert::same($seen, ['a', 'c']);
        });
    }

    #[Test]
    public function seekDoesNotCommitOrAutocommitAnAbandonedBatch(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $group = $kafka->groupId();
            $producer = $kafka->producer(new Producer\Config(defaultTopic: $topic));
            $producer->produceSync(new Record('a'));
            $producer->produceSync(new Record('b'));
            $consumer = $kafka->groupConsumer($topic, $group, autocommit: true);
            $seen = [];

            foreach ($consumer->consume() as $batch) {
                $seen[] = $batch[0]->value;

                if (\count($seen) === 1) {
                    $consumer->commitRecords($batch);
                } elseif (\count($seen) === 2) {
                    $consumer->seek($batch[0]->toTopicPartition(), 0);
                    $consumer->commitUncommitted();
                } else {
                    break;
                }
            }

            $consumer->close();
            Assert::same($seen, ['a', 'b', 'a']);
            Assert::same($kafka->committedOffset($group, $topic, 0), 1);
        });
    }

    #[Test]
    public function rejectsInvalidAssignments(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $partition = new Partition($topic, 0);
            $create = $kafka->client->createPartitionConsumer(...);
            $failure = thrown(static fn() => $create([$partition], $kafka->groupConfig()));
            Assert::instanceOf($failure, InvalidConfiguration::class);
            Assert::instanceOf(thrown(static fn() => $create([$partition, $partition])), InvalidConfiguration::class);
            $none = new Consumer\Config(autoOffsetReset: Consumer\AutoOffsetReset::None);
            Assert::instanceOf(thrown(static fn() => $create([$partition], $none)), InvalidConfiguration::class);
            $consumer = $create([new Partition($topic, 1)]);
            Assert::instanceOf(thrown($consumer->consume(...)), UnknownPartition::class);
        });
    }

    #[Test]
    public function explicitOffsetsDoNotRequireAResetPolicy(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $kafka->producer()->produceSync(new Record('a', topic: $topic));
            $consumer = $kafka->client->createPartitionConsumer(
                [new Partition($topic, 0, offset: 0)],
                new Consumer\Config(autoOffsetReset: Consumer\AutoOffsetReset::None),
            );
            Assert::same(array_column($kafka->consume($consumer, count: 1), 'value'), ['a']);
        });
    }

    #[Test]
    public function badChecksumIsFatalEvenAboveTheDecompressionLimit(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $kafka->producer()->produceSync(new Record('value', topic: $topic));
            $consumer = $kafka->directConsumer($topic, new Consumer\Config(
                crc32: new readonly class implements Crc32 {
                    #[\Override]
                    public function compute(string $data): int
                    {
                        return new Crc32\Native()->compute($data) ^ 1;
                    }
                },
                maxDecompressedBytes: 1,
            ));

            $failure = thrown(static fn() => iterator_to_array($consumer->consume()));
            Assert::instanceOf($failure, CorruptRecordBatch::class);
            Assert::instanceOf(thrown($consumer->consume(...)), ConsumerClosed::class);
        });
    }

    #[Test]
    #[DataSet([false])]
    #[DataSet([true])]
    public function seekInvalidatesPrefetchAndRewindsInsideBatch(bool $group): void
    {
        Kafka::test(static function (Kafka $kafka) use ($group): void {
            $topic = $kafka->topic();
            $tp = new TopicPartition($topic, 0);
            $producer = $kafka->producer(new Producer\Config(defaultTopic: $topic));
            $producer->produceSync([new Record('a'), new Record('b')]);
            $producer->produceSync(new Record('c'));
            $consumer = $group ? $kafka->groupConsumer($topic) : $kafka->directConsumer($topic);

            if ($group) {
                Assert::instanceOf(thrown(static fn() => $consumer->seek($tp, 0)), UnknownPartition::class);
            }

            foreach ($consumer->consume() as $batch) {
                Assert::same(array_column($batch, 'value'), ['a', 'b']);
                $consumer->seek($tp, 1);
                break;
            }

            Assert::same(array_column($kafka->consume($consumer, count: 2, timeout: sec(2)), 'value'), ['b', 'c']);
            $consumer->seek($tp, 0);
            Assert::same(array_column($kafka->consume($consumer, count: 2, timeout: sec(2)), 'value'), ['a', 'b']);
            $consumer->close();
            Assert::instanceOf(thrown(static fn() => $consumer->seek($tp, 0)), ConsumerClosed::class);
        });
    }

    #[Test]
    #[DataSet([false])]
    #[DataSet([true])]
    public function oversizedBatchPausesOnlyItsPartition(bool $group): void
    {
        Kafka::test(static function (Kafka $kafka) use ($group): void {
            $topic = $kafka->topic(partitions: 2);
            $producer = $kafka->producer(new Producer\Config(defaultTopic: $topic));
            $producer->produceSync(new Record('before', partition: 0));
            $producer->produceSync([new Record(str_repeat('x', 1024), partition: 0), new Record('x', partition: 0)]);
            $producer->produceSync(new Record('after', partition: 0));
            $consumer = $kafka->client->createConsumer($topic, new Consumer\Config(
                maxWait: ms(100),
                group: $group ? new Consumer\GroupConfig($kafka->groupId()) : null,
                maxDecompressedBytes: 512,
            ));

            $seen = [];
            $error = thrown(static function () use ($consumer, &$seen): void {
                foreach ($consumer->consume() as $batch) {
                    $seen[] = $batch[0]->value;
                }
            });
            Assert::same($seen, ['before']);
            Assert::instanceOf($error, DecompressedSizeExceeded::class);
            Assert::instanceOf($error->partition, TopicPartition::class);
            Assert::same($error->partition->topic, $topic);
            Assert::same([$error->partition->partition, $error->firstOffset, $error->nextOffset], [0, 1, 3]);

            $producer->produceSync(new Record('unaffected', partition: 1));
            Assert::same(array_column($kafka->consume($consumer, count: 1), 'value'), ['unaffected']);
            \assert($error->nextOffset !== null);
            $consumer->seek($error->partition, $error->nextOffset);
            Assert::same(array_column($kafka->consume($consumer, count: 1), 'value'), ['after']);
        });
    }
}
