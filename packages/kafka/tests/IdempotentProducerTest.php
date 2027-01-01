<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Retry;
use Testo\Test;
use Thesis\Async\Awaitable;
use Thesis\Kafka\Exception\ProduceTimedOut;
use Thesis\Kafka\Exception\ProtocolError;
use Thesis\Kafka\Producer\Record;
use Thesis\Kafka\Protocol\Error;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\ProduceLog;
use Thesis\Kafka\Testing\Setup;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

final readonly class IdempotentProducerTest
{
    /**
     * The topic takes only small records, so a large record fails on the broker.
     */
    private const array SMALL_RECORDS = ['max.message.bytes' => '1024'];

    #[Test]
    #[DataProvider([Kafka::class, 'versions'])]
    public function recordAfterFailedBatchIsDelivered(Setup $setup): void
    {
        $setup->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(configs: self::SMALL_RECORDS);
            $producer = $kafka->producer(new Producer\Config(enableIdempotence: true));

            Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

            self::assertTooLarge(thrown(static fn() => $producer->produceSync(self::large($topic))));

            Assert::same($producer->produceSync(new Record(value: 'second', topic: $topic))->offset, 1);

            $records = $kafka->consume($kafka->groupConsumer($topic), count: 2);

            Assert::same(self::values($records), ['first', 'second']);
        });
    }

    #[Test]
    public function recordsAfterEachFailedBatchAreDelivered(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(configs: self::SMALL_RECORDS);
            $producer = $kafka->producer(new Producer\Config(enableIdempotence: true));

            Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);
            self::assertTooLarge(thrown(static fn() => $producer->produceSync(self::large($topic))));
            Assert::same($producer->produceSync(new Record(value: 'second', topic: $topic))->offset, 1);
            self::assertTooLarge(thrown(static fn() => $producer->produceSync(self::large($topic))));
            Assert::same($producer->produceSync(new Record(value: 'third', topic: $topic))->offset, 2);
            Assert::same($producer->produceSync(new Record(value: 'fourth', topic: $topic))->offset, 3);

            $records = $kafka->consume($kafka->groupConsumer($topic), count: 4);

            Assert::same(self::values($records), ['first', 'second', 'third', 'fourth']);
        });
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function batchesBehindFailedBatchAreDeliveredInOrder(): void
    {
        $log = new ProduceLog();

        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->logger($log->logger())
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka) use ($log): void {
                $topic = $kafka->topic(configs: self::SMALL_RECORDS);
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(
                    linger: ms(20),
                    produceAttempts: 3,
                    enableIdempotence: true,
                ));

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                $proxy->stall();

                // The linger releases a batch for each record. The large one is in flight, the others wait.
                $large = $producer->produce(self::large($topic));
                self::waitForReleasedBatches($kafka, $log, count: 2);

                $results = [];

                for ($i = 0; $i < 3; ++$i) {
                    $results[] = $producer->produce(new Record(value: "v{$i}", topic: $topic));
                    self::waitForReleasedBatches($kafka, $log, count: 3 + $i);
                }

                Assert::same($log->attempts(), [1, 1]);

                // The large batch gets a new connection and the answer of the broker.
                $proxy->drop();
                $producer->flush();

                self::assertTooLarge($kafka->errorOf($large));
                Assert::same(
                    array_map(static fn(Awaitable $result) => $kafka->await($result)->offset, $results),
                    [1, 2, 3],
                );

                $records = $kafka->consume($kafka->groupConsumer($topic), count: 4);

                Assert::same(self::values($records), ['first', 'v0', 'v1', 'v2']);
            })
        ;
    }

    #[Test]
    public function failedBatchDoesNotDisturbAnotherPartition(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(partitions: 2, configs: self::SMALL_RECORDS);
            $producer = $kafka->producer(new Producer\Config(enableIdempotence: true));

            Assert::same($producer->produceSync(new Record(value: 'a0', topic: $topic, partition: 1))->offset, 0);
            Assert::same($producer->produceSync(new Record(value: 'b0', topic: $topic, partition: 0))->offset, 0);

            // The batch of partition 1 is in flight while the batch of partition 0 fails.
            $other = $producer->produce(new Record(value: 'a1', topic: $topic, partition: 1));
            $large = $producer->produce(self::large($topic, partition: 0));

            self::assertTooLarge($kafka->errorOf($large));
            Assert::same($kafka->await($other)->offset, 1);

            Assert::same($producer->produceSync(new Record(value: 'a2', topic: $topic, partition: 1))->offset, 2);
            Assert::same($producer->produceSync(new Record(value: 'a3', topic: $topic, partition: 1))->offset, 3);
            Assert::same($producer->produceSync(new Record(value: 'b1', topic: $topic, partition: 0))->offset, 1);

            $records = $kafka->consume($kafka->groupConsumer($topic), count: 6);
            $partitions = [];

            foreach ($records as $record) {
                $partitions[$record->partition][] = [$record->offset, $record->value];
            }
            ksort($partitions);

            Assert::same($partitions, [
                0 => [[0, 'b0'], [1, 'b1']],
                1 => [[0, 'a0'], [1, 'a1'], [2, 'a2'], [3, 'a3']],
            ]);
        });
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function recordAfterTimeoutWithoutWriteIsDelivered(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->timeout(sec(20))->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            [$proxy, $producer] = $kafka->proxiedProducer(
                config: new Producer\Config(
                    produceTimeout: ms(500),
                    produceAttempts: 2,
                    enableIdempotence: true,
                ),
                requestTimeout: ms(500),
            );

            Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

            // The broker gets no attempt of this record.
            $proxy->silence();
            $failure = thrown(static fn() => $producer->produceSync(new Record(value: 'lost', topic: $topic)));
            Assert::instanceOf($failure, ProduceTimedOut::class);
            $proxy->endSilence();

            Assert::same($producer->produceSync(new Record(value: 'second', topic: $topic))->offset, 1);

            $records = $kafka->consume($kafka->groupConsumer($topic), count: 2);

            Assert::same(self::values($records), ['first', 'second']);
        });
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function recordAfterTimeoutWithWriteIsDelivered(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->timeout(sec(20))->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            [$proxy, $producer] = $kafka->proxiedProducer(
                config: new Producer\Config(
                    produceTimeout: ms(500),
                    produceAttempts: 2,
                    enableIdempotence: true,
                ),
                requestTimeout: ms(500),
            );

            Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

            // The broker writes the record, but every answer comes after the end of the attempt.
            $proxy->delayAnswers(sec(1.5));
            $failure = thrown(static fn() => $producer->produceSync(new Record(value: 'late', topic: $topic)));
            Assert::instanceOf($failure, ProduceTimedOut::class);
            $proxy->delayAnswers(ms(0));

            // The broker has the failed record once, so the next record gets offset 2.
            Assert::same($producer->produceSync(new Record(value: 'second', topic: $topic))->offset, 2);

            $records = $kafka->consume($kafka->groupConsumer($topic), count: 3);

            Assert::same(self::values($records), ['first', 'late', 'second']);
        });
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function retriedBatchIsNotWrittenTwice(): void
    {
        $log = new ProduceLog();

        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->logger($log->logger())
            ->timeout(sec(30))
            ->test(static function (Kafka $kafka) use ($log): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(
                    config: new Producer\Config(
                        produceTimeout: sec(2),
                        produceAttempts: 3,
                        enableIdempotence: true,
                    ),
                    requestTimeout: sec(1),
                );

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                // The answer to the first attempt comes after the end of the attempt.
                $proxy->delayAnswers(sec(4));
                $result = $producer->produce(new Record(value: 'second', topic: $topic));

                // The consumer does not use the proxy. It sees that the broker wrote the record.
                $consumer = $kafka->directConsumer($topic, new Consumer\Config(pollTimeout: ms(100)));
                Assert::same(self::values($kafka->consume($consumer, count: 2)), ['first', 'second']);

                // The next attempt gets its answer in time.
                $proxy->delayAnswers(ms(0));

                Assert::same($kafka->await($result)->offset, 1);
                Assert::same($log->attempts(), [1, 1, 2]);
                Assert::same($producer->produceSync(new Record(value: 'third', topic: $topic))->offset, 2);

                $records = $kafka->consume($kafka->groupConsumer($topic), count: 3);

                Assert::same(self::values($records), ['first', 'second', 'third']);
            })
        ;
    }

    /**
     * @param non-empty-string $topic
     * @param ?non-negative-int $partition
     */
    private static function large(string $topic, ?int $partition = null): Record
    {
        return new Record(value: str_repeat('x', 4_096), topic: $topic, partition: $partition);
    }

    private static function assertTooLarge(mixed $failure): void
    {
        Assert::instanceOf($failure, ProtocolError::class);
        Assert::same(
            array_map(static fn(Error $error) => $error->code(), $failure->errors->errors),
            [ErrorCode::MessageTooLarge],
        );
    }

    /**
     * Waits until the producer has released this many batches since the start of the run.
     *
     * @param positive-int $count
     */
    private static function waitForReleasedBatches(Kafka $kafka, ProduceLog $log, int $count): void
    {
        $kafka
            ->poll(static fn() => \count($log->records('release batch')))
            ->expecting("{$count} released batches in the log")
            ->describedBy(static fn(int $released) => "{$released} released batches")
            ->until(static fn(int $released) => $released >= $count)
        ;
    }

    /**
     * @param list<Consumer\Record> $records
     * @return list<?string>
     */
    private static function values(array $records): array
    {
        return array_map(static fn(Consumer\Record $record) => $record->value, $records);
    }
}
