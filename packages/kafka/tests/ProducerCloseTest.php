<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Retry;
use Testo\Test;
use Thesis\Async\Awaitable;
use Thesis\Async\Cancelled;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Async\TimedOut;
use Thesis\Kafka\Exception\BatchFull;
use Thesis\Kafka\Exception\ProducerClosed;
use Thesis\Kafka\Exception\UnknownPartition;
use Thesis\Kafka\Producer\Produced;
use Thesis\Kafka\Producer\Record;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\LogRecord;
use Thesis\Kafka\Testing\ProduceCall;
use Thesis\Kafka\Testing\ProduceLog;
use function Thesis\Async\delay;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

final readonly class ProducerCloseTest
{
    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function closeWaitsForBatchInFlight(): void
    {
        $log = new ProduceLog();

        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->logger($log->logger())
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka, Group $tasks) use ($log): void {
                $topic = $kafka->topic();
                $crc = new class implements Crc32 {
                    public int $calls = 0;

                    public function compute(string $data): int
                    {
                        ++$this->calls;

                        return new Crc32\Native()->compute($data);
                    }
                };
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(produceAttempts: 3, crc32: $crc));

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                $proxy->stall();
                $result = $producer->produce(new Record(value: 'second', topic: $topic));
                $log->waitForAttempts($kafka, count: 2);

                $close = $tasks->task($producer->close(...));
                delay(ms(300));

                Assert::false($close->isDone);
                Assert::false($kafka->isDone($result));

                // The retry delivers the record on a new connection.
                $proxy->drop();
                $close->await();

                // close() returns after the broker has acknowledged the record.
                Assert::count($log->records('batch acknowledged'), 2);
                Assert::true($kafka->isDone($result));
                $produced = $kafka->await($result);
                Assert::same([$produced->topic, $produced->partition, $produced->offset], [$topic, 0, 1]);
                Assert::same($log->attempts(), [1, 1, 2]);
                Assert::same($crc->calls, 2);
            })
        ;
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function closeWithTimeoutFailsUndeliveredRecords(): void
    {
        $log = new ProduceLog();

        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->logger($log->logger())
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka) use ($log): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(produceAttempts: 3));

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                $proxy->stall();
                $inFlight = $producer->produce(new Record(value: 'second', topic: $topic));
                $log->waitForAttempts($kafka, count: 2);

                // The partition sends one batch at a time, so this batch waits in the queue.
                $queued = $producer->produce(new Record(value: 'third', topic: $topic));

                Assert::instanceOf(thrown(static fn() => timeout(ms(300), $producer->close(...))), TimedOut::class);

                Assert::same(
                    [get_debug_type($kafka->errorOf($inFlight)), get_debug_type($kafka->errorOf($queued))],
                    [ProducerClosed::class, ProducerClosed::class],
                );
                // Each aborted batch is logged with the number of its records.
                $aborted = array_map(
                    static fn(LogRecord $record) => $record->context['records'] ?? null,
                    $log->records('produce aborted'),
                );
                Assert::same($aborted, [1, 1]);
                // The queued batch is not sent after the time limit.
                Assert::same($log->attempts(), [1, 1]);
            })
        ;
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function secondCloseWaitsForFirst(): void
    {
        $log = new ProduceLog();

        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->logger($log->logger())
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka, Group $tasks) use ($log): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(produceAttempts: 3));

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                $proxy->stall();
                $result = $producer->produce(new Record(value: 'second', topic: $topic));
                $log->waitForAttempts($kafka, count: 2);

                $first = $tasks->task($producer->close(...));
                $second = $tasks->task($producer->close(...));
                delay(ms(300));

                Assert::false($first->isDone);
                Assert::false($second->isDone);

                // A closed producer has nothing to flush, so this does not wait for the broker.
                $producer->flush();

                $proxy->drop();
                $second->await();

                Assert::true($first->isDone);
                Assert::same($kafka->await($result)->offset, 1);
            })
        ;
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function flushWaitsForReleasedBatch(): void
    {
        $log = new ProduceLog();

        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->logger($log->logger())
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka, Group $tasks) use ($log): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(
                    linger: ms(5),
                    produceAttempts: 3,
                ));

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                $proxy->stall();
                $result = $producer->produce(new Record(value: 'second', topic: $topic));
                // The linger has released the batch, and its request waits for the silent broker.
                $log->waitForAttempts($kafka, count: 2);

                $flush = $tasks->task($producer->flush(...));
                delay(ms(300));

                Assert::false($flush->isDone);

                $proxy->drop();
                $flush->await();

                // flush() returns after the broker has acknowledged the record.
                Assert::count($log->records('batch acknowledged'), 2);
                Assert::true($kafka->isDone($result));
                Assert::same($kafka->await($result)->offset, 1);
            })
        ;
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function produceThatWaitsForMetadataFailsAtClose(): void
    {
        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka, Group $tasks): void {
                $first = $kafka->topic();
                $second = $kafka->topic();
                $other = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(
                    linger: ms(50),
                ));

                // Every connection of the producer goes through the proxy, and the stall makes them silent.
                Assert::same($producer->produceSync(new Record(value: 'first', topic: $first))->offset, 0);
                Assert::same($producer->produceSync(new Record(value: 'second', topic: $second))->offset, 0);

                $proxy->stall();

                // The producer asks the silent broker for the metadata of the other topic.
                $record = new Record(value: 'lost', topic: $other);
                $pending = ProduceCall::start(
                    tasks: $tasks,
                    call: static fn() => thrown(static fn() => $producer->produce($record)),
                    within: ms(200),
                );

                Assert::false($pending->isHandedOver);

                timeout(sec(5), $producer->close(...));

                Assert::instanceOf($pending->task->await(), ProducerClosed::class);

                // A batch or a linger timer of the failed produce would act now, and its failure would fail
                // the group of the run.
                delay(ms(200));
            })
        ;
    }

    #[Test]
    public function closeReleasesEverything(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $produced = null;

            $left = $kafka->tasksLeftAfter(static function () use ($kafka, $topic, &$produced): void {
                $producer = $kafka->producer();
                $produced = $producer->produceSync(new Record(value: 'r0', topic: $topic));
                $producer->close();
            });

            Assert::same($left, []);
            Assert::instanceOf($produced, Produced::class);
            Assert::same([$produced->topic, $produced->partition, $produced->offset], [$topic, 0, 0]);
        });
    }

    #[Test]
    public function closeDeliversEveryBatch(): void
    {
        $log = new ProduceLog();

        Kafka::connect()->logger($log->logger())->test(static function (Kafka $kafka) use ($log): void {
            $topic = $kafka->topic(partitions: 3);
            $producer = $kafka->producer(new Producer\Config(
                linger: sec(3),
                batchSize: 256,
            ));

            $results = [];

            for ($i = 0; $i < 12; ++$i) {
                // Two records do not fit into one batch. So each record releases the batch before it.
                $results[] = $producer->produce(
                    new Record(value: str_repeat((string) $i, 100), topic: $topic, partition: $i % 3),
                );
            }

            $producer->close();

            // close() returns after the broker has acknowledged every batch: one batch for each record.
            Assert::count($log->records('batch acknowledged'), 12);

            $offsets = [];

            foreach ($results as $result) {
                $produced = $kafka->await($result);
                $offsets[] = [$produced->partition, $produced->offset];
            }

            Assert::same($offsets, [
                [0, 0], [1, 0], [2, 0],
                [0, 1], [1, 1], [2, 1],
                [0, 2], [1, 2], [2, 2],
                [0, 3], [1, 3], [2, 3],
            ]);

            $consumer = $kafka->groupConsumer($topic);
            $records = $kafka->consume($consumer, count: 12);
            $values = array_map(static fn(Consumer\Record $record) => $record->value, $records);
            sort($values);

            $expected = array_map(static fn(int $i) => str_repeat((string) $i, 100), range(0, 11));
            sort($expected);

            Assert::same($values, $expected);
        });
    }

    #[Test]
    public function closedProducerRejectsRecords(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $used = $kafka->topic();
            $new = $kafka->topic();
            $producer = $kafka->producer();

            Assert::same($producer->produceSync(new Record(value: 'r0', topic: $used))->offset, 0);
            $producer->close();

            $calls = [
                static fn() => $producer->produce(new Record(value: 'r1', topic: $used)),
                static fn() => $producer->produceSync(new Record(value: 'r1', topic: $used)),
                static fn() => $producer->produce(new Record(value: 'r1', topic: $new)),
                static fn() => $producer->produceSync(new Record(value: 'r1', topic: $new)),
                static fn() => $producer->produce([new Record(value: 'r1', topic: $new)]),
            ];

            $failures = array_map(static fn(\Closure $call) => thrown($call)::class, $calls);

            $producer->flush();
            $producer->close();

            // The linger timer of a batch would fire now, and its failure would fail the group of the run.
            delay(ms(100));

            Assert::same($failures, array_fill(0, 5, ProducerClosed::class));
        });
    }

    #[Test]
    public function bulkProduceKeepsDeliveryOfFullBatch(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer(new Producer\Config(
                batchSize: 400,
                flushManually: true,
            ));

            $results = $producer->produce([
                new Record(value: str_repeat('a', 180), topic: $topic),
                new Record(value: str_repeat('b', 180), topic: $topic),
                new Record(value: 'c', topic: $topic),
            ]);
            \assert(\count($results) === 3);

            $producer->flush();

            Assert::same(self::failures($kafka, $results), [null, BatchFull::class, null]);
            Assert::same($kafka->await($results[0])->offset, 0);
            Assert::same($kafka->await($results[2])->offset, 1);
        });
    }

    #[Test]
    public function bulkProduceKeepsDeliveryOfUnknownPartition(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer();

            $results = $producer->produce([
                new Record(value: 'a', topic: $topic, partition: 0),
                new Record(value: 'b', topic: $topic, partition: 5),
                new Record(value: 'c', topic: $topic, partition: 0),
            ]);
            \assert(\count($results) === 3);

            Assert::same(self::failures($kafka, $results), [null, UnknownPartition::class, null]);
            Assert::same($kafka->await($results[0])->offset, 0);
            Assert::same($kafka->await($results[2])->offset, 1);
        });
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function failedProducerIdReachesEveryCaller(): void
    {
        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->timeout(sec(30))
            ->test(static function (Kafka $kafka, Group $tasks): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(enableIdempotence: true));

                $proxy->disconnect();

                $calls = array_map(
                    static function (string $value) use ($tasks, $producer, $topic) {
                        $record = new Record(value: $value, topic: $topic);

                        return $tasks->task(static fn() => thrown(static fn() => $producer->produce($record)));
                    },
                    ['a', 'b'],
                );

                $failures = array_map(static fn($call) => $call->await() instanceof NetworkException, $calls);

                // One caller alone gets the error too.
                $failures[] = thrown(static fn() => $producer->produce(new Record(value: 'c', topic: $topic)))
                    instanceof NetworkException;

                // An unhandled failure of the shared request would fail the group of the run now.
                delay(ms(100));

                Assert::same($failures, [true, true, true]);

                $proxy->reconnect();

                // The second batch uses the same producer id, so the broker accepts its sequence.
                $first = $producer->produceSync(new Record(value: 'd', topic: $topic));
                $second = $producer->produceSync(new Record(value: 'e', topic: $topic));
                Assert::same([$first->topic, $first->partition, $first->offset], [$topic, 0, 0]);
                Assert::same([$second->topic, $second->partition, $second->offset], [$topic, 0, 1]);
            })
        ;
    }

    #[Test]
    public function bulkProduceThrowsCancellationOfCall(): void
    {
        Kafka::test(static function (Kafka $kafka, Group $tasks): void {
            $known = $kafka->topic();
            $new = $kafka->topic();
            $producer = $kafka->producer(new Producer\Config(
                batchSize: 400,
                flushManually: true,
            ));

            // The metadata of this topic is in the cache now.
            $warm = $producer->produce(new Record(value: 'warm', topic: $known));
            $producer->flush();
            Assert::same($kafka->await($warm)->offset, 0);

            /** @var Deferred<null> */
            $started = new Deferred();

            /** @var Deferred<null> */
            $cancelled = new Deferred();

            $failure = null;

            // The task of the call is cancelled before the call starts: it waits under shield() until the cancellation.
            // The full batch does not stop the call. The wait for the metadata of the new topic does.
            $records = [
                new Record(value: str_repeat('a', 180), topic: $known),
                new Record(value: str_repeat('b', 180), topic: $known),
                new Record(value: 'c', topic: $new),
            ];

            $call = $tasks->task(static function () use ($started, $cancelled, $producer, $records, &$failure): void {
                $started->complete(null);
                shield($cancelled->await(...));

                $failure = thrown(static fn() => $producer->produce($records));
            });

            $started->await();
            $call->cancel();
            $cancelled->complete(null);

            Assert::instanceOf(thrown($call->await(...)), TaskCancelled::class);
            Assert::instanceOf($failure, Cancelled::class);

            // The records of the call are gone. Their failures must not fail the group of the run.
            delay(ms(100));
        });
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function produceThatWaitsForQueueFailsAtClose(): void
    {
        $log = new ProduceLog();

        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->logger($log->logger())
            ->timeout(sec(20))
            ->test(static function (Kafka $kafka, Group $tasks) use ($log): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(
                    linger: sec(3),
                    produceAttempts: 3,
                    batchSize: 256,
                ));

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                $proxy->stall();

                // Two records do not fit into one batch. So each record releases the batch before it.
                // The first batch is in flight, the next ones wait in the queues of the sender,
                // until a call waits to push its full batch.
                $calls = [];
                $results = [];

                for ($i = 0; $i < 10; ++$i) {
                    $record = new Record(value: str_repeat((string) $i, 100), topic: $topic);
                    $call = ProduceCall::start(
                        tasks: $tasks,
                        call: static fn() => self::produceUnlessClosed($producer, $record),
                        within: ms(100),
                    );
                    $calls[] = $call;

                    if (!$call->isHandedOver) {
                        break;
                    }

                    $result = $call->task->await();
                    \assert($result instanceof Awaitable);
                    $results[] = $result;
                }

                $log->waitForAttempts($kafka, count: 2);

                $waiting = array_pop($calls);
                \assert($waiting !== null);
                Assert::false($waiting->isHandedOver);
                Assert::false($waiting->task->isDone);

                Assert::instanceOf(thrown(static fn() => timeout(ms(200), $producer->close(...))), TimedOut::class);

                Assert::instanceOf($waiting->task->await(), ProducerClosed::class);

                // The records of the other calls are in batches. They fail when the time limit of close() ends.
                $failures = array_map(
                    static fn(Awaitable $result) => get_debug_type($kafka->errorOf($result)),
                    $results,
                );
                Assert::int(\count($failures))->greaterThanOrEqual(2);
                Assert::same(array_unique($failures), [ProducerClosed::class]);
                Assert::same($log->attempts(), [1, 1]);

                // A batch of the last record would be released by its linger timer, and its failure would fail
                // the group of the run.
                delay(ms(200));
            })
        ;
    }

    /**
     * @return Awaitable<Produced>|ProducerClosed the result of the record when the record is in a batch,
     *     or the failure of a call that waited for the queue of its partition when close() was called
     */
    private static function produceUnlessClosed(Producer $producer, Record $record): Awaitable|ProducerClosed
    {
        try {
            return $producer->produce($record);
        } catch (ProducerClosed $closed) {
            return $closed;
        }
    }

    /**
     * @param list<Awaitable<Produced>> $results
     * @return list<?class-string> the class of the error of each record, or null for an acknowledged record
     */
    private static function failures(Kafka $kafka, array $results): array
    {
        return array_map(static function (Awaitable $result) use ($kafka): ?string {
            $error = $kafka->errorOf($result);

            return $error === null ? null : $error::class;
        }, $results);
    }
}
