<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Kafka\Consumer\AutoOffsetReset;
use Thesis\Kafka\Exception\ProtocolError;
use Thesis\Kafka\Exception\UnknownPartition;
use Thesis\Kafka\Exception\UnknownTopic;
use Thesis\Kafka\Protocol\Error\TopicError;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\Testing\Kafka;
use function Thesis\Async\all;
use function Thesis\Async\now;
use function Thesis\Time\sec;
use function Thesis\Time\toSecFloat;

/**
 * The tests create topics without the wait of the kit. A new topic is used at
 * once, so a broker may not know it yet.
 */
final readonly class TopicLookupTest
{
    private const int TOPICS = 30;

    #[Test]
    public function newProducerFindsNewTopic(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            all(array_map(
                static fn(int $i) => static function () use ($kafka, $i): void {
                    $topic = self::createTopic($kafka);

                    $record = new Producer\Record(value: "value-{$i}", topic: $topic);
                    $produced = $kafka->producer()->produceSync($record);

                    Assert::same($produced->topic, $topic);
                    Assert::same($produced->partition, 0);
                    Assert::same($produced->offset, 0);
                },
                range(0, self::TOPICS - 1),
            ));
        });
    }

    #[Test]
    public function newDirectConsumerFindsNewTopic(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $producer = $kafka->producer();

            all(array_map(
                static fn(int $i) => static function (Group $group) use ($kafka, $producer, $i): void {
                    $topic = self::createTopic($kafka);

                    $consumer = $kafka->directConsumer($topic, new Consumer\Config(
                        autoOffsetReset: AutoOffsetReset::Earliest,
                    ));

                    // The consumer starts first, so it looks up the topic before the producer does.
                    $consuming = $group->task(static fn() => $kafka->consume($consumer, 1));

                    $producer->produceSync(new Producer\Record(value: "value-{$i}", topic: $topic));

                    self::assertOneRecord($consuming->await(), $topic, "value-{$i}");
                },
                range(0, self::TOPICS - 1),
            ));
        });
    }

    #[Test]
    public function newGroupConsumerFindsNewTopic(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $producer = $kafka->producer();

            all(array_map(
                static fn(int $i) => static function (Group $group) use ($kafka, $producer, $i): void {
                    $topic = self::createTopic($kafka);

                    $consumer = $kafka->groupConsumer($topic);

                    // The consumer starts first, so it looks up the topic before the producer does.
                    $consuming = $group->task(static fn() => $kafka->consume($consumer, 1));

                    $producer->produceSync(new Producer\Record(value: "value-{$i}", topic: $topic));

                    self::assertOneRecord($consuming->await(), $topic, "value-{$i}");
                },
                range(0, self::TOPICS - 1),
            ));
        });
    }

    #[Test]
    public function produceToMissingTopicFailsAfterRetries(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topicName();
            $producer = $kafka->producer();

            $start = now();
            $failure = thrown(static fn() => $producer->produce(new Producer\Record(value: 'value', topic: $topic)));
            $elapsed = toSecFloat(now()->sub($start));

            Assert::instanceOf($failure, UnknownTopic::class);
            Assert::same($failure->topic, $topic);
            // The lookup asks again with a backoff. The shortest backoff sum is 0.75 seconds.
            Assert::float($elapsed)->greaterThan(0.7)->lessThan(5.0);
        });
    }

    #[Test]
    public function produceToInvalidTopicFailsAtOnceWithTopicError(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $producer = $kafka->producer();
            $record = new Producer\Record(value: 'value', topic: 'invalid topic name!');

            $start = now();
            $failure = thrown(static fn() => $producer->produce($record));
            $elapsed = toSecFloat(now()->sub($start));

            Assert::instanceOf($failure, ProtocolError::class);
            $errors = $failure->errors->ofCode(ErrorCode::InvalidTopicException);
            Assert::count($errors, 1);
            $error = $errors[0] ?? null;
            Assert::instanceOf($error, TopicError::class);
            Assert::same($error->topic, 'invalid topic name!');
            // A not retriable error is not asked again.
            Assert::float($elapsed)->lessThan(0.5);
        });
    }

    #[Test]
    public function producerSeesNewPartitionsAfterMetadataMaxAge(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = self::createTopic($kafka);
            $producer = $kafka->producer(client: $kafka->createClient(metadataMaxAge: sec(1)));

            $first = $producer->produceSync(new Producer\Record(value: 'first', topic: $topic, partition: 0));
            Assert::same($first->partition, 0);
            Assert::same($first->offset, 0);

            $response = $kafka->client->request(new Generated\CreatePartitionsRequest(
                topics: [
                    new Generated\CreatePartitionsRequest\CreatePartitionsTopic(
                        name: $topic,
                        count: 3,
                        assignments: null,
                    ),
                ],
                timeoutMs: 10_000,
                validateOnly: false,
            ));
            Assert::same($response->results[0]->errorCode ?? null, 0);

            $produced = $kafka
                ->poll(static function () use ($producer, $topic): ?Producer\Produced {
                    try {
                        return $producer->produceSync(new Producer\Record(value: 'new', topic: $topic, partition: 2));
                    } catch (UnknownPartition) {
                        return null;
                    }
                })
                ->expecting('a record in the new partition 2')
                ->until(static fn(?Producer\Produced $produced) => $produced !== null)
            ;

            Assert::instanceOf($produced, Producer\Produced::class);
            Assert::same($produced->topic, $topic);
            Assert::same($produced->partition, 2);
            Assert::same($produced->offset, 0);
        });
    }

    #[Test]
    public function concurrentProducesOnNewProducerSucceed(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = self::createTopic($kafka);
            $producer = $kafka->producer();

            $results = all(array_map(
                static fn(int $i) => static fn() => $producer->produceSync(
                    new Producer\Record(value: "value-{$i}", topic: $topic),
                ),
                range(0, 19),
            ));

            $offsets = [];

            foreach ($results as $produced) {
                Assert::same($produced->topic, $topic);
                Assert::same($produced->partition, 0);
                $offsets[] = $produced->offset;
            }

            sort($offsets);
            Assert::same($offsets, range(0, 19));
        });
    }

    /**
     * @param list<Consumer\Record> $records
     */
    private static function assertOneRecord(array $records, string $topic, string $value): void
    {
        Assert::count($records, 1);
        $record = $records[0] ?? null;
        Assert::instanceOf($record, Consumer\Record::class);
        Assert::same($record->topic, $topic);
        Assert::same($record->partition, 0);
        Assert::same($record->offset, 0);
        Assert::same($record->value, $value);
    }

    /**
     * Creates a topic and does not wait until the brokers know it.
     *
     * @return non-empty-string
     */
    private static function createTopic(Kafka $kafka): string
    {
        $topic = $kafka->topicName();

        $response = $kafka->client->request(new Generated\CreateTopicsRequest(
            topics: [
                new Generated\CreateTopicsRequest\CreatableTopic(
                    name: $topic,
                    numPartitions: 1,
                    replicationFactor: 1,
                    assignments: [],
                    configs: [],
                ),
            ],
            timeoutMs: 10_000,
            validateOnly: false,
        ));

        Assert::same($response->topics[0]->errorCode ?? null, 0);

        return $topic;
    }
}
