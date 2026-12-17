<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Psr\Log\LogLevel;
use Testo\Assert;
use Testo\Retry;
use Testo\Test;
use Thesis\Async\TimedOut;
use Thesis\Kafka\Exception\BatchFull;
use Thesis\Kafka\Exception\InvalidConfiguration;
use Thesis\Kafka\Exception\ProtocolError;
use Thesis\Kafka\Producer\Partitioner\RoundRobinPartitioner;
use Thesis\Kafka\Producer\Record;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\MemoryLog;
use Thesis\Kafka\Testing\ProduceLog;
use Time\Duration;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Async\timeout;
use function Thesis\Time\ms;
use function Thesis\Time\toMs;

#[Retry(maxAttempts: 5, markFlaky: true)]
final readonly class ProducerTest
{
    /**
     * The topic takes only small records, so a large record fails on the broker.
     */
    private const array SMALL_RECORDS = ['max.message.bytes' => '1024'];

    #[Test]
    public function lingerDelaysAcknowledgement(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();

            $producer = $kafka->producer(new Producer\Config(
                linger: ms(300),
            ));

            // The first record of the topic loads its metadata, so the time starts after it.
            $producer->produceSync(new Record(value: 'warm', topic: $topic));

            $startedAt = now();
            $produced = $producer->produce(new Record(value: 'linger-test', topic: $topic));

            // produce() returns once the record is in a batch, before the linger ends.
            Assert::int(self::msSince($startedAt))->lessThan(100);
            Assert::false($kafka->isDone($produced));

            $result = $kafka->await($produced);
            $elapsed = self::msSince($startedAt);

            Assert::int($elapsed)->greaterThanOrEqual(200)->lessThan(1000);
            Assert::same($result->topic, $topic);
            Assert::same($result->partition, 0);
            Assert::int($result->offset ?? -1)->greaterThanOrEqual(0);
        });
    }

    #[Test]
    public function fullBatchBypassesLingerAndResolvesImmediately(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(partitions: 3);

            $startedAt = now();

            $producer = $kafka->producer(new Producer\Config(
                linger: ms(3000),
                batchSize: 256,
                partitioner: new RoundRobinPartitioner(),
            ));

            $results = $producer->produceSync([
                new Record(
                    value: str_repeat('a', 180),
                    topic: $topic,
                    partition: 2,
                ),
                new Record(
                    value: str_repeat('b', 180),
                    topic: $topic,
                    partition: 2,
                ),
            ]);

            $elapsed = self::msSince($startedAt);

            Assert::int($elapsed)->lessThan(1000);
            \assert(\count($results) === 2);
            Assert::same($results[0]->topic, $topic);
            Assert::same($results[0]->partition, 2);
            Assert::int($results[0]->offset ?? -1)->greaterThanOrEqual(0);
            Assert::same($results[1]->topic, $topic);
            Assert::same($results[1]->partition, 2);
            Assert::same($results[1]->offset, ($results[0]->offset ?? 0) + 1);
        });
    }

    #[Test]
    public function closeDrainsBufferedRecordsWithoutWaitingForLinger(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();

            $producer = $kafka->producer(new Producer\Config(
                linger: ms(3000),
            ));

            $produced = $producer->produce(new Record(value: 'close-drain-test', topic: $topic));

            $startedAt = now();
            $producer->close();
            $elapsed = self::msSince($startedAt);

            // close() returns after the record has its result.
            Assert::true($kafka->isDone($produced));
            $result = $kafka->await($produced);

            Assert::int($elapsed)->lessThan(100);
            Assert::same($result->topic, $topic);
            Assert::same($result->partition, 0);
            Assert::int($result->offset ?? -1)->greaterThanOrEqual(0);
        });
    }

    #[Test]
    public function manualFlushKeepsDeliveriesPendingUntilExplicitFlush(): void
    {
        $log = new ProduceLog();

        Kafka::connect()->logger($log->logger())->test(static function (Kafka $kafka) use ($log): void {
            $topic = $kafka->topic(partitions: 3);

            $producer = $kafka->producer(new Producer\Config(
                manualFlush: true,
            ));

            $produced = $producer->produce([
                new Record(value: 'manual-flush-0', topic: $topic, partition: 2),
                new Record(value: 'manual-flush-1', topic: $topic, partition: 2),
            ]);
            \assert(\count($produced) === 2);

            delay(ms(200));

            Assert::false($kafka->isDone($produced[0]));
            Assert::false($kafka->isDone($produced[1]));
            Assert::same($log->attempts(), []);

            $producer->flush();

            // flush() returns after the broker has acknowledged the batch of both records.
            Assert::count($log->records('batch acknowledged'), 1);
            Assert::true($kafka->isDone($produced[0]));
            Assert::true($kafka->isDone($produced[1]));

            $results = array_map($kafka->await(...), $produced);

            Assert::same($results[0]->topic, $topic);
            Assert::same($results[1]->topic, $topic);
            Assert::same($results[0]->partition, 2);
            Assert::same($results[1]->partition, 2);
            Assert::int($results[0]->offset ?? -1)->greaterThanOrEqual(0);
            Assert::same($results[1]->offset, ($results[0]->offset ?? 0) + 1);
        });
    }

    #[Test]
    public function missingTopicFailsOnlyTheAffectedRecord(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $producer = $kafka->producer();
            $missing = new Record('missing');
            $valid = new Record('valid', topic: $kafka->topic());

            Assert::instanceOf(thrown(static fn() => $producer->produce($missing)), InvalidConfiguration::class);
            $results = $producer->produce([$missing, $valid]);
            \assert(\count($results) === 2);
            Assert::instanceOf($kafka->errorOf($results[0]), InvalidConfiguration::class);
            Assert::same($kafka->await($results[1])->offset, 0);

            $failure = thrown(static fn() => $producer->produceSync([$missing]));
            Assert::instanceOf($failure, InvalidConfiguration::class);
        });
    }

    #[Test]
    public function manualFlushThrowsBatchFull(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(partitions: 3);

            $producer = $kafka->producer(new Producer\Config(
                batchSize: 256,
                manualFlush: true,
            ));

            $first = $producer->produce(new Record(value: str_repeat('a', 180), topic: $topic, partition: 2));

            $failure = thrown(static fn() => $producer->produce(new Record(
                value: str_repeat('b', 180),
                topic: $topic,
                partition: 2,
            )));

            Assert::instanceOf($failure, BatchFull::class);
            Assert::same(
                $failure->getMessage(),
                'Batch is full in manual-flush mode; call flush() and retry the produce().',
            );

            $producer->flush();

            $firstResult = $kafka->await($first);

            Assert::same($firstResult->topic, $topic);
            Assert::same($firstResult->partition, 2);
            Assert::same($firstResult->offset, 0);

            $second = $producer->produce(new Record(value: 'after-flush', topic: $topic, partition: 2));

            $producer->flush();

            $secondResult = $kafka->await($second);

            Assert::same($secondResult->topic, $topic);
            Assert::same($secondResult->partition, 2);
            Assert::same($secondResult->offset, 1);
        });
    }

    #[Test]
    public function idempotentProducerPublishesSuccessfully(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(partitions: 3);

            $producer = $kafka->producer(new Producer\Config(
                idempotent: true,
            ));

            $result = $producer->produceSync(new Record(
                value: 'idempotent-test',
                topic: $topic,
                partition: 2,
            ));

            Assert::same($result->topic, $topic);
            Assert::same($result->partition, 2);
            Assert::same($result->offset, 0);
        });
    }

    #[Test]
    public function awaitGivesTheSameResultEveryTime(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer();

            $produced = $producer->produce(new Record(value: 'once', topic: $topic));
            $producer->flush();

            // flush() returns after the record has its result.
            Assert::true($kafka->isDone($produced));
            $result = $kafka->await($produced);
            Assert::same([$result->topic, $result->partition, $result->offset], [$topic, 0, 0]);

            Assert::same($kafka->await($produced), $result);
        });
    }

    #[Test]
    public function awaitThrowsTheSameDeliveryErrorEveryTime(): void
    {
        $log = new MemoryLog();

        Kafka::connect()->logger($log)->test(static function (Kafka $kafka) use ($log): void {
            $topic = $kafka->topic(configs: self::SMALL_RECORDS);
            $producer = $kafka->producer();

            $produced = $producer->produce(self::large($topic));
            $producer->flush();

            Assert::true($kafka->isDone($produced));
            $error = $kafka->errorOf($produced);
            Assert::instanceOf($error, ProtocolError::class);
            Assert::same($kafka->errorOf($produced), $error);

            // The sender logs the failure of the batch once, the awaits add no record to the log.
            Assert::count($log->records(level: LogLevel::ERROR), 1);
            Assert::count($log->records('produce failed permanently', LogLevel::ERROR), 1);
        });
    }

    #[Test]
    public function awaitThatTimesOutDoesNotStopDelivery(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer(new Producer\Config(linger: ms(500)));

            $produced = $producer->produce(new Record(value: 'late', topic: $topic));

            // The linger keeps the record in its batch longer than this caller waits.
            Assert::instanceOf(thrown(static fn() => timeout(ms(50), $produced->await(...))), TimedOut::class);
            Assert::false($kafka->isDone($produced));

            Assert::same($kafka->await($produced)->offset, 0);
        });
    }

    #[Test]
    public function failedRecordThatNobodyAwaitsIsLoggedAndFailsNothing(): void
    {
        $log = new MemoryLog();

        Kafka::connect()->logger($log)->test(static function (Kafka $kafka) use ($log): void {
            $topic = $kafka->topic(configs: self::SMALL_RECORDS);
            $producer = $kafka->producer();

            $producer->produce(self::large($topic));
            $producer->flush();

            // A failure that reached a group or the loop would fail the run now.
            delay(ms(100));

            Assert::same($producer->produceSync(new Record(value: 'after', topic: $topic))->offset, 0);

            $errors = $log->records(level: LogLevel::ERROR);
            Assert::count($errors, 1);
            \assert(\count($errors) === 1);
            Assert::same($errors[0]->message, 'produce failed permanently');
            Assert::same($errors[0]->context['topic'] ?? null, $topic);
            Assert::same($errors[0]->context['partition'] ?? null, 0);
        });
    }

    #[Test]
    public function listGivesResultsInOrderOfRecords(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(partitions: 3);
            $producer = $kafka->producer(new Producer\Config(batchSize: 256));

            // Two records do not fit into one batch, so the records go in several batches of one partition.
            $records = array_map(
                static fn(int $i) => new Record(value: str_repeat((string) $i, 100), topic: $topic, partition: 1),
                range(0, 5),
            );

            $produced = $producer->produce($records);
            $producer->flush();

            Assert::same(
                array_map(static fn($result) => $kafka->await($result)->offset, $produced),
                range(0, 5),
            );
        });
    }

    #[Test]
    public function queueFailureOfSingleRecordIsThrown(): void
    {
        $log = new MemoryLog();

        Kafka::connect()->logger($log)->test(static function (Kafka $kafka) use ($log): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer(new Producer\Config(batchSize: 256, manualFlush: true));

            $first = $producer->produce(new Record(value: str_repeat('a', 180), topic: $topic));
            $full = new Record(value: str_repeat('b', 180), topic: $topic);

            $failure = thrown(static fn() => $producer->produce($full));

            Assert::instanceOf($failure, BatchFull::class);

            $producer->flush();

            Assert::same($kafka->await($first)->offset, 0);
            // The caller has got the failure, so the producer does not log it.
            Assert::same($log->records(level: LogLevel::ERROR), []);
        });
    }

    #[Test]
    public function produceSyncLogsEveryQueueFailureAndThrowsTheFirst(): void
    {
        $log = new MemoryLog();

        Kafka::connect()->logger($log)->test(static function (Kafka $kafka) use ($log): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer(new Producer\Config(batchSize: 256, manualFlush: true));
            $record = new Record(value: str_repeat('a', 180), topic: $topic);
            $producer->produce($record);

            $failure = thrown(static fn() => $producer->produceSync([$record, $record]));

            Assert::instanceOf($failure, BatchFull::class);
            $errors = $log->records('produce failed', LogLevel::ERROR);
            Assert::count($errors, 2);
            Assert::same($errors[0]->context['exception'] ?? null, $failure);
            Assert::instanceOf($errors[1]->context['exception'] ?? null, BatchFull::class);
        });
    }

    #[Test]
    public function queueFailureOfListFailsResultOfRecordAndIsLogged(): void
    {
        $log = new MemoryLog();

        Kafka::connect()->logger($log)->test(static function (Kafka $kafka) use ($log): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer(new Producer\Config(batchSize: 400, manualFlush: true));

            $produced = $producer->produce([
                new Record(value: str_repeat('a', 180), topic: $topic),
                new Record(value: str_repeat('b', 180), topic: $topic),
                new Record(value: 'c', topic: $topic),
            ]);
            \assert(\count($produced) === 3);

            // The failure before the batch is the result of its record at once, the other records wait for flush().
            Assert::true($kafka->isDone($produced[1]));
            Assert::instanceOf($kafka->errorOf($produced[1]), BatchFull::class);
            Assert::false($kafka->isDone($produced[0]));

            $errors = $log->records(level: LogLevel::ERROR);
            Assert::count($errors, 1);
            \assert(\count($errors) === 1);
            Assert::same($errors[0]->message, 'produce failed');
            Assert::same($errors[0]->context['topic'] ?? null, $topic);
            Assert::instanceOf($errors[0]->context['exception'] ?? null, BatchFull::class);

            $producer->flush();

            Assert::same($kafka->await($produced[0])->offset, 0);
            Assert::same($kafka->await($produced[2])->offset, 1);
            Assert::count($log->records(level: LogLevel::ERROR), 1);
        });
    }

    /**
     * @param non-empty-string $topic
     */
    private static function large(string $topic): Record
    {
        return new Record(value: str_repeat('x', 4_096), topic: $topic);
    }

    private static function msSince(Duration $start): int
    {
        return toMs(now()->sub($start), \RoundingMode::TowardsZero);
    }
}
