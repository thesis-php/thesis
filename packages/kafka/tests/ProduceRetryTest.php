<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Retry;
use Testo\Test;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\TimedOut;
use Thesis\Kafka\Exception\ProducerClosed;
use Thesis\Kafka\Exception\ProtocolError;
use Thesis\Kafka\Exception\UnknownPartition;
use Thesis\Kafka\Producer\Record;
use Thesis\Kafka\Protocol\Error;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\LogRecord;
use Thesis\Kafka\Testing\ProduceLog;
use function Thesis\Async\timeout;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use function Thesis\Time\toSecFloat;

final readonly class ProduceRetryTest
{
    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function recordIsDeliveredAfterConnectionsWereDropped(): void
    {
        $log = new ProduceLog();

        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->logger($log->logger())
            ->timeout(sec(10))
            ->test(static function (Kafka $kafka) use ($log): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(produceAttempts: 3));

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                // The produce request stays on the silent connection until the proxy drops it.
                $proxy->stall();
                $result = $producer->produce(new Record(value: 'second', topic: $topic));
                $log->waitForAttempts($kafka, count: 2);
                $proxy->drop();

                $produced = $kafka->await($result);

                Assert::same([$produced->topic, $produced->partition, $produced->offset], [$topic, 0, 1]);
                Assert::same($log->attempts(), [1, 1, 2]);

                $retries = $log->records('produce failed, retrying');
                Assert::same(\count($retries), 1);
                Assert::instanceOf($retries[0]->context['exception'] ?? null, NetworkException::class);

                // The first backoff is at least 50 ms. A retry without a wait comes in less than 1 ms.
                $attempts = $log->records('producing batch');
                Assert::float(self::seconds($retries[0] ?? null, $attempts[2] ?? null))->greaterThan(0.04);
            })
        ;
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function produceFailsAfterAllAttemptsWhenBrokerIsGone(): void
    {
        $log = new ProduceLog();

        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->logger($log->logger())
            ->timeout(sec(10))
            ->test(static function (Kafka $kafka) use ($log): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(produceAttempts: 3));

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                $proxy->disconnect();

                $failure = thrown(static fn() => $producer->produceSync(new Record(value: 'second', topic: $topic)));

                Assert::instanceOf($failure, NetworkException::class);
                // The metadata refresh between two attempts fails too, but the next attempt still runs.
                Assert::same($log->attempts(), [1, 1, 2, 3]);
                Assert::same(\count($log->records('produce failed, retrying')), 2);

                // The two backoffs are at least 50 ms and 100 ms. Attempts without a wait take a few ms.
                $attempts = $log->records('producing batch');
                Assert::float(self::seconds($attempts[1] ?? null, $attempts[3] ?? null))->greaterThan(0.12);
            })
        ;
    }

    #[Test]
    public function unknownPartitionIsNotRetried(): void
    {
        $log = new ProduceLog();

        Kafka::connect()->logger($log->logger())->test(static function (Kafka $kafka) use ($log): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer();

            $record = new Record(value: 'lost', topic: $topic, partition: 5);
            $failure = thrown(static fn() => $producer->produceSync($record));

            Assert::instanceOf($failure, UnknownPartition::class);
            Assert::same([$failure->topic, $failure->partition], [$topic, 5]);
            Assert::same(\count($log->records('produce failed, retrying')), 0);
        });
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function cancelledProduceIsNotRetried(): void
    {
        $log = new ProduceLog();

        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->logger($log->logger())
            ->timeout(sec(10))
            ->test(static function (Kafka $kafka) use ($log): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(produceAttempts: 3));

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                $proxy->stall();
                $result = $producer->produce(new Record(value: 'second', topic: $topic));
                $log->waitForAttempts($kafka, count: 2);

                // The time limit of close() cancels the produce request that waits for the silent broker.
                Assert::instanceOf(thrown(static fn() => timeout(ms(200), $producer->close(...))), TimedOut::class);

                Assert::instanceOf($kafka->errorOf($result), ProducerClosed::class);
                Assert::same($log->attempts(), [1, 1]);
                Assert::same(\count($log->records('produce failed, retrying')), 0);
            })
        ;
    }

    #[Test]
    #[Retry(maxAttempts: 5, markFlaky: true)]
    public function produceCancelledDuringBackoffIsNotRetried(): void
    {
        /** @var Deferred<null> */
        $retrying = new Deferred();

        // Close the producer at once while it waits before the next attempt.
        $log = new ProduceLog(static function (LogRecord $record) use ($retrying): void {
            if ($record->message === 'produce failed, retrying' && !$retrying->isDone) {
                $retrying->complete(null);
            }
        });

        Kafka
            ::connect(Kafka::PROXIED_BROKER)
            ->logger($log->logger())
            ->timeout(sec(10))
            ->test(static function (Kafka $kafka, Group $tasks) use ($log, $retrying): void {
                $topic = $kafka->topic();
                [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(produceAttempts: 3));

                Assert::same($producer->produceSync(new Record(value: 'first', topic: $topic))->offset, 0);

                // The first backoff is at least 50 ms, so the time limit of close() ends before the next attempt.
                $close = $tasks->task(static function () use ($retrying, $producer): \Throwable {
                    $retrying->await();

                    return thrown(static fn() => timeout(ms(1), $producer->close(...)));
                });

                $proxy->disconnect();

                $failure = thrown(static fn() => $producer->produceSync(new Record(value: 'second', topic: $topic)));

                Assert::instanceOf($failure, ProducerClosed::class);
                Assert::instanceOf($close->await(), TimedOut::class);
                Assert::same($log->attempts(), [1, 1]);
                Assert::same(\count($log->records('produce failed, retrying')), 1);
            })
        ;
    }

    #[Test]
    public function errorThatCannotBeRetriedFailsOnFirstAttempt(): void
    {
        $log = new ProduceLog();

        Kafka::connect()->logger($log->logger())->test(static function (Kafka $kafka) use ($log): void {
            $topic = $kafka->topic(configs: ['max.message.bytes' => '1024']);
            $producer = $kafka->producer();

            $record = new Record(value: str_repeat('x', 4096), topic: $topic);
            $failure = thrown(static fn() => $producer->produceSync($record));

            Assert::instanceOf($failure, ProtocolError::class);
            Assert::same(
                array_map(static fn(Error $error) => $error->code(), $failure->errors->errors),
                [ErrorCode::MessageTooLarge],
            );

            // The partition sends one batch at a time. So the next record waits
            // until the producer is done with the first one.
            Assert::same($producer->produceSync(new Record(value: 'small', topic: $topic))->offset, 0);
            Assert::same($log->attempts(), [1, 1]);
        });
    }

    private static function seconds(?LogRecord $from, ?LogRecord $to): float
    {
        Assert::instanceOf($from, LogRecord::class);
        Assert::instanceOf($to, LogRecord::class);

        return toSecFloat($to->time->sub($from->time));
    }
}
