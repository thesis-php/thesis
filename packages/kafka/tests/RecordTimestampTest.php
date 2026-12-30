<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Test;
use Thesis\Kafka\Consumer\AutoOffsetReset;
use Thesis\Kafka\Consumer\TimestampType;
use Thesis\Kafka\Testing\Kafka;

final readonly class RecordTimestampTest
{
    #[Test]
    public function defaultsToCreateTime(): void
    {
        $record = new Consumer\Record(
            topic: 'events',
            partition: 0,
            offset: 0,
            key: null,
            value: 'first',
            headers: [],
            timestamp: 1000,
            leaderEpoch: -1,
            producerId: -1,
            producerEpoch: -1,
        );

        Assert::same($record->timestampType, TimestampType::CreateTime);
    }

    #[Test]
    public function logAppendTimeIsSharedByTheBatch(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(configs: ['message.timestamp.type' => 'LogAppendTime']);
            $start = (int) (microtime(true) * 1000);
            [$first, $second] = self::roundTrip($kafka, $topic, $start - 60_000);

            Assert::int($first->timestamp)->greaterThanOrEqual($start);
            Assert::same($second->timestamp, $first->timestamp);
            Assert::same($first->timestampType, TimestampType::LogAppendTime);
            Assert::same($second->timestampType, TimestampType::LogAppendTime);
        });
    }

    #[Test]
    public function createTimeBelongsToEachRecord(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $timestamp = (int) (microtime(true) * 1000) - 60_000;
            [$first, $second] = self::roundTrip($kafka, $kafka->topic(), $timestamp);

            Assert::same($first->timestamp, $timestamp);
            Assert::same($second->timestamp, $timestamp + 1);
            Assert::same($first->timestampType, TimestampType::CreateTime);
            Assert::same($second->timestampType, TimestampType::CreateTime);
        });
    }

    /**
     * @param non-empty-string $topic
     * @return array{Consumer\Record, Consumer\Record}
     */
    private static function roundTrip(Kafka $kafka, string $topic, int $timestamp): array
    {
        \assert($timestamp >= 0);
        $producer = $kafka->producer(new Producer\Config(defaultTopic: $topic, flushManually: true));
        $results = $producer->produce([
            new Producer\Record('first', partition: 0, timestamp: $timestamp),
            new Producer\Record('second', partition: 0, timestamp: $timestamp + 1),
        ]);
        $producer->flush();

        foreach ($results as $result) {
            $kafka->await($result);
        }

        $consumer = $kafka->directConsumer($topic, new Consumer\Config(autoOffsetReset: AutoOffsetReset::Earliest));
        $records = $kafka->consume($consumer, count: 2);
        \assert(\count($records) === 2);

        return [$records[0], $records[1]];
    }
}
