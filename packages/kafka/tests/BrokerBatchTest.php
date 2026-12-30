<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;
use Thesis\Async\Awaitable;
use Thesis\Kafka\Exception\ProduceTimedOut;
use Thesis\Kafka\Exception\ProtocolError;
use Thesis\Kafka\Producer\Record;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Testing\Kafka;
use function Thesis\Async\delay;
use function Thesis\Time\ms;

final readonly class BrokerBatchTest
{
    #[Test]
    #[DataSet([true])]
    #[DataSet([false])]
    public function partitionsShareOneRequest(bool $manual): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->test(static function (Kafka $kafka) use ($manual): void {
            $topic = self::writableTopic($kafka, partitions: 3);
            [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(
                defaultTopic: $topic,
                linger: ms(100),
                flushManually: $manual,
                enableIdempotence: true,
            ));
            $proxy->countProduceRequests = true;

            foreach ([1, 2] as $offset) {
                $results = [];

                foreach ([2, 0, 1] as $partition) {
                    $results[$partition] = $producer->produce(new Record('hello', partition: $partition));

                    if (!$manual && $partition === 2) {
                        // The other batches open later in the same linger interval.
                        delay(ms(20));
                    }
                }

                if ($manual) {
                    $producer->flush();
                }

                foreach ($results as $partition => $result) {
                    $produced = $kafka->await($result);
                    Assert::same([$produced->partition, $produced->offset], [$partition, $offset]);
                }

                Assert::same($proxy->produceRequests, $offset);
            }
        });
    }

    #[Test]
    public function retriesOnlyThePartitionWhoseLeaderMoved(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            // At least two of the four partitions share a leader on the three brokers.
            $topic = $kafka->topic(partitions: 4, replicas: 3);
            $metadata = $kafka->waitUntilTopicReady($topic, 4);
            $partitions = [];

            foreach (($metadata->topics[0] ?? throw new \LogicException())->partitions as $partition) {
                $partitions[$partition->leaderId][] = $partition->partitionIndex;
            }

            $pair = array_find($partitions, static fn(array $group) => \count($group) >= 2);
            \assert($pair !== null && $pair[0] >= 0 && $pair[1] >= 0);
            [$moving, $stable] = $pair;
            $producer = $kafka->producer(new Producer\Config(defaultTopic: $topic, flushManually: true));
            $records = [new Record('moving', partition: $moving), new Record('stable', partition: $stable)];
            $results = $producer->produce($records);

            // The producer still has the original leader in its metadata.
            $kafka->moveLeader($topic, $moving);
            $producer->flush();
            Assert::same(array_map(static fn(Awaitable $result) => $kafka->await($result)->offset, $results), [0, 0]);

            // Without idempotence, a retry of the successful batch would take offset 1.
            $next = $producer->produce($records);
            $producer->flush();
            Assert::same(array_map(static fn(Awaitable $result) => $kafka->await($result)->offset, $next), [1, 1]);
        });
    }

    #[Test]
    public function oneTopicCanFailInASharedRequest(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->test(static function (Kafka $kafka): void {
            $healthy = self::writableTopic($kafka);
            $small = self::writableTopic($kafka, configs: ['max.message.bytes' => '1024']);
            $config = new Producer\Config(flushManually: true, enableIdempotence: true);
            [$proxy, $producer] = $kafka->proxiedProducer($config);
            $proxy->countProduceRequests = true;
            $failed = $producer->produce(new Record(str_repeat('x', 2048), topic: $small));
            $first = $producer->produce(new Record('first', topic: $healthy));
            $producer->flush();

            $error = $kafka->errorOf($failed);
            Assert::instanceOf($error, ProtocolError::class);
            Assert::same(array_first($error->errors->errors)?->code(), ErrorCode::MessageTooLarge);
            Assert::same($kafka->await($first)->offset, 1);
            Assert::same($proxy->produceRequests, 1);

            $next = $producer->produce(new Record('next', topic: $healthy));
            $producer->flush();
            Assert::same($kafka->await($next)->offset, 2);
        });
    }

    #[Test]
    public function sharedTimeoutNamesEachPartition(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->test(static function (Kafka $kafka): void {
            $topic = self::writableTopic($kafka, partitions: 2);
            [$proxy, $producer] = $kafka->proxiedProducer(
                config: new Producer\Config(
                    defaultTopic: $topic,
                    produceTimeout: ms(500),
                    produceAttempts: 1,
                    flushManually: true,
                ),
                requestTimeout: ms(500),
            );
            // Open the Produce connection before stalling the proxy's existing sockets.
            $warmup = $producer->produce(new Record('warmup', partition: 0));
            $producer->flush();
            Assert::same($kafka->await($warmup)->offset, 1);

            $results = $producer->produce([new Record('a', partition: 0), new Record('b', partition: 1)]);
            $proxy->countProduceRequests = true;
            $proxy->stall();
            $producer->flush();

            foreach ($results as $partition => $result) {
                $error = $kafka->errorOf($result);
                Assert::instanceOf($error, ProduceTimedOut::class);
                Assert::same([$error->topic, $error->partition], [$topic, $partition]);
            }

            Assert::same($proxy->produceRequests, 1);
        });
    }

    #[Test]
    public function pipelinedBatchesOfOnePartitionUseSeparateRequests(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->test(static function (Kafka $kafka): void {
            $topic = self::writableTopic($kafka);
            [$proxy, $producer] = $kafka->proxiedProducer(new Producer\Config(
                defaultTopic: $topic,
                batchSize: 1,
                maxInflightProduceRequest: 2,
            ));
            $proxy->countProduceRequests = true;
            $results = $producer->produceSync([new Record('first'), new Record('second')]);
            Assert::same(array_column($results, 'offset'), [1, 2]);
            Assert::same($proxy->produceRequests, 2);
        });
    }

    #[Test]
    public function matchesTopicIdsAcrossTopicsWithTheSamePartitionIndex(): void
    {
        Kafka::connect(...Kafka::KAFKA_4_SEEDS)->test(static function (Kafka $kafka): void {
            $first = $kafka->topic();
            $second = $kafka->topic();
            $producer = $kafka->producer(new Producer\Config(flushManually: true));
            $warmup = $producer->produce(new Record('warmup', topic: $first));
            $producer->flush();
            Assert::same($kafka->await($warmup)->offset, 0);

            $left = $producer->produce(new Record('left', topic: $first));
            $right = $producer->produce(new Record('right', topic: $second));
            $producer->flush();
            Assert::same($kafka->await($left)->offset, 1);
            Assert::same($kafka->await($right)->offset, 0);
        });
    }

    #[Test]
    public function noAcknowledgementsCompleteAllPartitionsAfterWrite(): void
    {
        Kafka::connect(...Kafka::KAFKA_4_SEEDS)->test(static function (Kafka $kafka): void {
            $topic = $kafka->topic(partitions: 2);
            $producer = $kafka->producer(new Producer\Config(
                defaultTopic: $topic,
                acks: Producer\Acks::None,
                flushManually: true,
            ));
            $results = $producer->produce([new Record('a', partition: 0), new Record('b', partition: 1)]);
            $producer->close();

            foreach ($results as $partition => $result) {
                $produced = $kafka->await($result);
                Assert::same([$produced->partition, $produced->offset], [$partition, null]);
            }
        });
    }

    /**
     * Metadata can show a leader before it accepts writes. Let a separate producer handle
     * NOT_LEADER_FOR_PARTITION before counting requests or disabling retries.
     *
     * @param positive-int $partitions
     * @param array<non-empty-string, string> $configs
     * @return non-empty-string
     */
    private static function writableTopic(Kafka $kafka, int $partitions = 1, array $configs = []): string
    {
        $topic = $kafka->topic(partitions: $partitions, configs: $configs);
        $producer = $kafka->producer(new Producer\Config(defaultTopic: $topic));

        for ($partition = 0; $partition < $partitions; ++$partition) {
            $producer->produceSync(new Record('warmup', partition: $partition));
        }

        $producer->close();

        return $topic;
    }
}
