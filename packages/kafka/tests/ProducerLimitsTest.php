<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;
use Thesis\Kafka\Producer\Internal\AsyncProducer;
use Thesis\Kafka\Producer\Internal\Idempotency;
use Thesis\Kafka\Producer\Internal\IdempotencyCoordinator;
use Thesis\Kafka\Producer\Record;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\LogRecord;
use Thesis\Kafka\Testing\ProduceLog;
use Thesis\Kafka\Testing\Setup;

final readonly class ProducerLimitsTest
{
    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function batchCanCrossTheLastSequence(Setup $setup): void
    {
        $log = new ProduceLog();
        $setup->logger($log->logger())->test(static function (Kafka $kafka) use ($log) {
            $topic = $kafka->topic();
            $producer = $kafka->producer(new Producer\Config(defaultTopic: $topic, enableIdempotence: true));
            $numbers = self::numbers($producer);
            $numbers->initialize();
            // The broker accepts a nonzero first sequence on a fresh partition.
            $numbers->next(new TopicPartition($topic, 0), 0x7F_FF_FF_FF);
            $producer->produceSync([new Record('last'), new Record('zero')]);
            Assert::same($producer->produceSync(new Record('one'))->offset, 2);
            $attempts = self::firstAttempts($log);
            Assert::same($attempts[0]->context['baseSequence'] ?? null, 0x7F_FF_FF_FF);
            Assert::same($attempts[1]->context['baseSequence'] ?? null, 1);
        });
    }

    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function queuedBatchGetsANewProducerIdAfterTheLastEpoch(Setup $setup): void
    {
        $log = new ProduceLog();
        $setup->logger($log->logger())->test(static function (Kafka $kafka) use ($log) {
            $topic = $kafka->topic(partitions: 2, configs: ['max.message.bytes' => '1024']);
            $producer = $kafka->producer(new Producer\Config(
                defaultTopic: $topic,
                batchSize: 1,
                enableIdempotence: true,
            ));
            $producer->produceSync(new Record('other', partition: 1));
            $numbers = self::numbers($producer);
            $original = $numbers->initialize();
            new \ReflectionProperty($numbers, 'idempotency')->setValue(
                $numbers,
                new Idempotency($original->producerId, 0x7FFF),
            );

            $failed = $producer->produce(new Record(str_repeat('x', 4096), partition: 0));
            $queued = $producer->produce(new Record('next', partition: 0));
            $error = $kafka->errorOf($failed);
            Assert::instanceOf($error, Exception\ProtocolError::class);
            Assert::true($error->errors->has(ErrorCode::MessageTooLarge));
            Assert::same($kafka->await($queued)->offset, 0);
            Assert::same($producer->produceSync(new Record('again', partition: 1))->offset, 1);
            $replacement = $numbers->initialize();
            Assert::true($replacement->producerId !== $original->producerId);
            Assert::count($log->records('producer id obtained'), 2);
            $attempts = self::firstAttempts($log);
            Assert::same($attempts[1]->context['producerEpoch'] ?? null, 0x7FFF);
            Assert::same($attempts[2]->context['producerId'] ?? null, $replacement->producerId);
            Assert::same($attempts[2]->context['producerEpoch'] ?? null, 0);
            Assert::same($attempts[3]->context['baseSequence'] ?? null, 0);
        });
    }

    /**
     * @return list<LogRecord>
     */
    private static function firstAttempts(ProduceLog $log): array
    {
        return array_values(array_filter(
            $log->records('producing batch'),
            static fn(LogRecord $record) => ($record->context['attempt'] ?? null) === 1,
        ));
    }

    private static function numbers(Producer $producer): IdempotencyCoordinator
    {
        $numbers = new \ReflectionProperty(AsyncProducer::class, 'idempotencyCoordinator')->getValue($producer);
        \assert($numbers instanceof IdempotencyCoordinator);

        return $numbers;
    }
}
