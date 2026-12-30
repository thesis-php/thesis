<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Retry;
use Testo\Test;
use Thesis\Async\Awaitable;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\Task;
use Thesis\Async\TaskCancelled;
use Thesis\Async\TimedOut;
use Thesis\Kafka\Exception\UnknownTopic;
use Thesis\Kafka\Producer\Partitioner\RoundRobin;
use Thesis\Kafka\Producer\Produced;
use Thesis\Kafka\Producer\Record;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\LogRecord;
use Thesis\Kafka\Testing\ProduceCall;
use Thesis\Kafka\Testing\ProduceLog;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

final readonly class ProducerConcurrencyTest
{
    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function concurrentProduceToOnePartitionLosesNoRecord(): void
    {
        self::concurrentProduceToOnePartition(enableIdempotence: false);
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function concurrentIdempotentProduceToOnePartitionLosesNoRecord(): void
    {
        self::concurrentProduceToOnePartition(enableIdempotence: true);
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function recordThatFillsBatchAloneWaitsForSlowPartition(): void
    {
        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka, Group $tasks): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(self::fullBatchConfig());

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                $proxy->stall();

                // Each record is larger than a batch, so each call releases its own batch at once.
                [$calls, $waitingCall] = self::produceUntilCallWaits(
                    tasks: $tasks,
                    producer: $producer,
                    topic: $topic,
                    partition: 0,
                    size: 300,
                );

                // One batch is in flight, and one batch waits for it. The next call waits.
                Assert::count($calls, 2);

                $proxy->drop();
                $results = self::flushUntilDone($kafka, $producer, [...$calls, $waitingCall->task]);

                Assert::same(self::partitionOffsets($kafka, $results), [[0, 1], [0, 2], [0, 3]]);

                $records = $kafka->consume($kafka->groupConsumer($topic), count: 4);

                Assert::same(
                    self::values($records),
                    ['first', str_repeat('0', 300), str_repeat('1', 300), str_repeat('2', 300)],
                );
            })
        ;
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function slowPartitionDoesNotBlockBatchesOfAnother(): void
    {
        $log = new ProduceLog();

        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->logger($log->logger())
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka, Group $tasks) use ($log): void {
                $topic = $kafka->topic(partitions: 2);
                [$proxy, $producer] = $kafka->proxiedProducer(self::fullBatchConfig());

                $first = $producer->produceSync(new Record(value: 'first', topic: $topic, partition: 0));
                Assert::same($first->offset, 0);

                $proxy->stall();

                [$calls, $waitingCall] = self::produceUntilCallWaits(
                    tasks: $tasks,
                    producer: $producer,
                    topic: $topic,
                    partition: 0,
                );
                $log->waitForAttempts($kafka, count: 2);

                // The record fills a batch at once, so the batch is released without a linger.
                $other = new Record(value: str_repeat('o', 300), topic: $topic, partition: 1);
                $otherCall = ProduceCall::start(tasks: $tasks, call: static fn() => $producer->produce($other));
                Assert::true($otherCall->isHandedOver);

                $kafka
                    ->poll(static fn() => self::attemptPartitions($log))
                    ->expecting('a produce attempt for partition 1')
                    ->describedBy(static fn(array $partitions) => json_encode($partitions, JSON_THROW_ON_ERROR))
                    ->until(static fn(array $partitions) => \in_array(1, $partitions, true))
                ;

                // The batches of partition 0 still wait behind the batch in flight.
                Assert::false($waitingCall->task->isDone);
                Assert::same(self::attemptPartitions($log), [0, 0, 1]);

                $proxy->drop();
                $results = self::flushUntilDone($kafka, $producer, [...$calls, $waitingCall->task, $otherCall->task]);

                Assert::same(self::partitionOffsets($kafka, $results), [[0, 1], [0, 2], [0, 3], [1, 0]]);
            })
        ;
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function slowPartitionDoesNotBlockProduceToAnother(): void
    {
        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka, Group $tasks): void {
                $topic = $kafka->topic(partitions: 2);
                [$proxy, $producer] = $kafka->proxiedProducer(self::fullBatchConfig());

                $first = $producer->produceSync(new Record(value: 'first', topic: $topic, partition: 0));
                Assert::same($first->offset, 0);

                $proxy->stall();

                [$calls, $waitingCall] = self::produceUntilCallWaits(
                    tasks: $tasks,
                    producer: $producer,
                    topic: $topic,
                    partition: 0,
                );

                // Two records do not fit into one batch, so the second call releases a full batch of partition 1.
                // Partition 0 stays silent until the drop, so a call blocked by it would not hand its record over.
                $others = [];

                for ($i = 0; $i < 2; ++$i) {
                    $other = new Record(value: str_repeat((string) $i, 100), topic: $topic, partition: 1);
                    $otherCall = ProduceCall::start(tasks: $tasks, call: static fn() => $producer->produce($other));

                    Assert::true($otherCall->isHandedOver);
                    $others[] = $otherCall->task;
                }

                Assert::false($waitingCall->task->isDone);

                $proxy->drop();
                $results = self::flushUntilDone($kafka, $producer, [...$calls, $waitingCall->task, ...$others]);

                Assert::same(self::partitionOffsets($kafka, $results), [[0, 1], [0, 2], [0, 3], [1, 0], [1, 1]]);
            })
        ;
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function batchesOfPartitionKeepOrder(): void
    {
        $log = new ProduceLog();

        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->logger($log->logger())
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka) use ($log): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(
                    linger: ms(20),
                    produceAttempts: 3,
                ));

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                $proxy->stall();

                // The linger releases a batch for each record. The first one is in flight, the others wait.
                $values = [];

                for ($i = 0; $i < 5; ++$i) {
                    $values[] = "v{$i}";
                    $producer->produce(new Record(value: "v{$i}", topic: $topic));
                    self::waitForReleasedBatches($kafka, $log, count: 2 + $i);
                }

                Assert::same($log->attempts(), [1, 1]);

                $proxy->drop();
                $producer->flush();

                $records = $kafka->consume($kafka->groupConsumer($topic), count: 6);

                Assert::same(
                    array_map(static fn(Consumer\Record $record) => $record->value, $records),
                    ['first', ...$values],
                );
            })
        ;
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function cancelledWaitDoesNotQueueRecord(): void
    {
        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka, Group $tasks): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(self::fullBatchConfig());

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                $proxy->stall();

                [$calls, $waitingCall] = self::produceUntilCallWaits(
                    tasks: $tasks,
                    producer: $producer,
                    topic: $topic,
                    partition: 0,
                );

                $waitingCall->task->cancel();

                Assert::instanceOf(thrown($waitingCall->task->await(...)), TaskCancelled::class);

                $proxy->drop();
                $results = self::flushUntilDone($kafka, $producer, $calls);

                Assert::same(self::partitionOffsets($kafka, $results), [[0, 1], [0, 2]]);

                // The record of the cancelled call is not in the topic, so the next record gets the next offset.
                Assert::same($producer->produceSync(new Record(value: 'last', topic: $topic))->offset, 3);
            })
        ;
    }

    #[Test]
    public function fullBatchWithFreePartitionIgnoresCancellation(): void
    {
        Kafka::test(static function (Kafka $kafka, Group $tasks): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer(self::fullBatchConfig());

            // The metadata of the topic is in the cache now.
            Assert::same($producer->produceSync(new Record(value: 'warm', topic: $topic))->offset, 0);

            /** @var Deferred<null> */
            $started = new Deferred();

            /** @var Deferred<null> */
            $cancelled = new Deferred();

            $records = [
                new Record(value: str_repeat('a', 100), topic: $topic),
                new Record(value: str_repeat('b', 100), topic: $topic),
            ];

            /** @var list<Awaitable<Produced>> */
            $results = [];

            // The task of the calls is cancelled before they start: it waits under shield() until the cancellation.
            $calls = $tasks->task(static function () use ($started, $cancelled, $producer, $records, &$results): void {
                $started->complete(null);
                shield($cancelled->await(...));

                // The second record releases the batch of the first one. The partition takes it at once,
                // so nothing waits: both records are handed over.
                foreach ($records as $record) {
                    $results[] = $producer->produce($record);
                }
            });

            $started->await();
            $calls->cancel();
            $cancelled->complete(null);

            Assert::instanceOf(thrown($calls->await(...)), TaskCancelled::class);

            $producer->flush();

            Assert::same(array_map(static fn(Awaitable $result) => $kafka->await($result)->offset, $results), [1, 2]);

            Assert::same(
                array_map(
                    static fn(Consumer\Record $record) => [$record->partition, $record->offset, $record->value],
                    $kafka->consume($kafka->directConsumer($topic), count: 3),
                ),
                [[0, 0, 'warm'], [0, 1, str_repeat('a', 100)], [0, 2, str_repeat('b', 100)]],
            );
        });
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function produceSyncTimeoutEndsWaitForDelivery(): void
    {
        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(produceAttempts: 3));

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                $proxy->stall();

                $failure = thrown(static fn() => timeout(
                    ms(300),
                    static fn() => $producer->produceSync(new Record(value: 'second', topic: $topic)),
                ));

                $proxy->drop();
                $records = $kafka->consume($kafka->groupConsumer($topic), count: 2);

                Assert::instanceOf($failure, TimedOut::class);
                Assert::same(self::values($records), ['first', 'second']);
            })
        ;
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function bulkProduceSyncTimeoutEndsWaitForDelivery(): void
    {
        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(produceAttempts: 3));

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                $proxy->stall();

                $failure = thrown(static fn() => timeout(ms(300), static fn() => $producer->produceSync([
                    new Record(value: 'second', topic: $topic),
                    new Record(value: 'third', topic: $topic),
                ])));

                $proxy->drop();
                $records = $kafka->consume($kafka->groupConsumer($topic), count: 3);

                Assert::instanceOf($failure, TimedOut::class);
                Assert::same(self::values($records), ['first', 'second', 'third']);
            })
        ;
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function produceSyncTimeoutLeavesFailedRecordsHandled(): void
    {
        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(produceAttempts: 3));

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                $proxy->stall();

                $calls = [
                    static fn() => $producer->produceSync(new Record(value: 'second', topic: $topic)),
                    static fn() => $producer->produceSync([new Record(value: 'third', topic: $topic)]),
                ];

                $failures = array_map(
                    static fn(\Closure $call) => thrown(static fn() => timeout(ms(200), $call))::class,
                    $calls,
                );

                // The records fail now. Nobody waits for them any more, and a failure that nobody handles
                // would fail the group of the run.
                $close = thrown(static fn() => timeout(ms(200), $producer->close(...)));

                Assert::same($failures, [TimedOut::class, TimedOut::class]);
                Assert::instanceOf($close, TimedOut::class);
            })
        ;
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function lingerOfDeletedTopicFailsRecord(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(partitions: 2);
            $client = $kafka->createClient(metadataMaxAge: ms(200));
            $producer = $kafka->producer(new Producer\Config(
                linger: sec(2),
                partitioner: new RoundRobin(),
            ), client: $client);

            $result = $producer->produce(new Record(value: 'lost', topic: $topic));

            // The periodic refresh drops the deleted topic from the cache before the linger ends.
            $kafka->deleteTopic($topic);

            Assert::instanceOf(thrown(static fn() => $kafka->await($result, within: sec(30))), UnknownTopic::class);
        });
    }

    private static function concurrentProduceToOnePartition(bool $enableIdempotence): void
    {
        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka, Group $tasks) use ($enableIdempotence): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(self::fullBatchConfig($enableIdempotence));

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                $proxy->stall();

                [$calls, $waitingCall] = self::produceUntilCallWaits(
                    tasks: $tasks,
                    producer: $producer,
                    topic: $topic,
                    partition: 0,
                );

                // One batch is in flight, and one full batch waits for it. The next call waits.
                Assert::count($calls, 2);

                // The full batch of the first call still waits for the partition, so this call waits too.
                $second = new Record(value: 'second-call', topic: $topic);
                $secondCall = ProduceCall::start(
                    tasks: $tasks,
                    call: static fn() => $producer->produce($second),
                    within: ms(100),
                );

                Assert::false($secondCall->isHandedOver);
                Assert::false($waitingCall->task->isDone);

                // Both calls go on after the drop, and each one uses the batch that is open at that moment.
                $proxy->drop();
                $results = self::flushUntilDone($kafka, $producer, [...$calls, $waitingCall->task, $secondCall->task]);

                $offsets = array_map(static fn(array $offset) => $offset[1], self::partitionOffsets($kafka, $results));
                sort($offsets);
                Assert::same($offsets, [1, 2, 3, 4]);

                $records = $kafka->consume($kafka->groupConsumer($topic), count: 5);
                $values = self::values($records);
                sort($values);

                $expected = ['first', 'second-call', str_repeat('0', 100), str_repeat('1', 100), str_repeat('2', 100)];
                sort($expected);

                Assert::same($values, $expected);
            })
        ;
    }

    /**
     * Two records do not fit into one batch, so each record releases the batch
     * before it. The first batch is in flight behind the stalled proxy.
     */
    private static function fullBatchConfig(bool $enableIdempotence = false): Producer\Config
    {
        return new Producer\Config(
            linger: sec(3),
            produceAttempts: 3,
            batchSize: 256,
            enableIdempotence: $enableIdempotence,
        );
    }

    /**
     * Produces records in tasks of their own until a call does not hand its record over in 100 ms:
     * it waits for the slow partition.
     *
     * @param non-empty-string $topic
     * @param non-negative-int $partition
     * @param positive-int $size the size of each record value
     * @return array{list<Task<Awaitable<Produced>>>, ProduceCall<Awaitable<Produced>>} the tasks of the calls
     *     that have handed their records over, and the call that waits
     */
    private static function produceUntilCallWaits(
        Group $tasks,
        Producer $producer,
        string $topic,
        int $partition,
        int $size = 100,
    ): array {
        $calls = [];

        for ($i = 0; $i < 10; ++$i) {
            $record = new Record(value: str_repeat((string) $i, $size), topic: $topic, partition: $partition);
            $call = ProduceCall::start(
                tasks: $tasks,
                call: static fn() => $producer->produce($record),
                within: ms(100),
            );

            if (!$call->isHandedOver) {
                return [$calls, $call];
            }

            $calls[] = $call->task;
        }

        throw new \RuntimeException('No call waits.');
    }

    /**
     * Flushes the producer until every record has its result: a waiting call hands its record over
     * only after the partition has taken the batch before it, so one flush can come too early for it.
     *
     * @param list<Task<Awaitable<Produced>>> $calls the tasks of the calls of produce(), one record each
     * @return list<Awaitable<Produced>> the result of each record, in the order of $calls
     */
    private static function flushUntilDone(Kafka $kafka, Producer $producer, array $calls): array
    {
        $kafka
            ->poll(static function () use ($kafka, $producer, $calls): int {
                $producer->flush();

                return \count(array_filter(
                    $calls,
                    static fn(Task $call) => !$call->isDone || !$kafka->isDone($call->await()),
                ));
            })
            ->expecting('every record has its result')
            ->describedBy(static fn(int $waiting) => "{$waiting} records without a result")
            ->until(static fn(int $waiting) => $waiting === 0)
        ;

        return array_map(static fn(Task $call) => $call->await(), $calls);
    }

    /**
     * @param list<Awaitable<Produced>> $results
     * @return list<array{int, ?int}> the partition and the offset of each record
     */
    private static function partitionOffsets(Kafka $kafka, array $results): array
    {
        return array_map(static function (Awaitable $result) use ($kafka): array {
            $produced = $kafka->await($result);

            return [$produced->partition, $produced->offset];
        }, $results);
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
     * @return list<mixed> the partition of each produce attempt in the log
     */
    private static function attemptPartitions(ProduceLog $log): array
    {
        return array_map(
            static fn(LogRecord $record) => $record->context['partition'] ?? null,
            $log->records('producing batch'),
        );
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
