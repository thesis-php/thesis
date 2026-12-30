<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Test;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\MemoryLog;
use function Thesis\Async\delay;
use function Thesis\Async\timeout;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

final readonly class GroupMembershipTest
{
    #[Test]
    public function staticMemberIsFencedAndItsReplacementKeepsTheSlotOnClose(): void
    {
        Kafka::test(static function (Kafka $kafka) {
            $topic = $kafka->topic();
            $kafka->producer()->produceSync(new Producer\Record(value: 'first', topic: $topic));
            $groupId = $kafka->groupId();
            $config = new Consumer\Config(group: new Consumer\GroupConfig(
                groupId: $groupId,
                groupInstanceId: 'worker',
                heartbeatInterval: ms(200),
            ));

            $first = $kafka->client->createConsumer([$topic], $config);
            Assert::same($kafka->consume($first, 1)[0]->value ?? null, 'first');
            $second = $kafka->client->createConsumer([$topic], $config);
            Assert::same($kafka->consume($second, 1)[0]->value ?? null, 'first');

            $failure = thrown(static fn() => timeout(sec(5), static fn() => iterator_to_array($first->consume())));
            Assert::instanceOf($failure, Exception\ProtocolError::class);
            Assert::true($failure->errors->has(ErrorCode::FencedInstanceID));

            $second->close();
            Assert::same(array_column($kafka->describeMembers($groupId), 'groupInstanceId'), ['worker']);
        });
    }

    #[Test]
    public function closeDuringFirstJoinReleasesThePendingMember(): void
    {
        Kafka::test(static function (Kafka $kafka) {
            $topic = $kafka->topic();
            $groupId = $kafka->groupId();
            $kafka->producer()->produceSync(new Producer\Record(value: 'first', topic: $topic));
            $first = $kafka->groupConsumer($topic, $groupId, heartbeatInterval: sec(5));
            $kafka->consume($first, 1);
            $original = $kafka->groupMembers($groupId);

            // The coordinator holds the next JoinGroup until the first member sends a heartbeat.
            $next = $kafka->groupConsumer($topic, $groupId);
            $next->consume();
            $kafka->poll(static fn() => $kafka->groupMembers($groupId))
                ->expecting('a second member waiting to join')
                ->within(sec(3))
                ->until(static fn(array $members) => \count($members) === 2)
            ;
            $next->close();
            Assert::same($kafka->groupMembers($groupId), $original);
        });
    }

    #[Test]
    public function heartbeatSurvivesCoordinatorOutage(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->test(static function (Kafka $kafka) {
            $topic = $kafka->topic();
            $producer = $kafka->producer();
            $producer->produceSync(new Producer\Record(value: 'before', topic: $topic));
            [$proxy, $consumer] = $kafka->proxiedGroupConsumer(
                $topic,
                requestTimeout: ms(300),
                sessionTimeout: sec(8),
                heartbeatInterval: ms(200),
            );
            Assert::same($kafka->consume($consumer, 1)[0]->value ?? null, 'before');
            $consumer->commitUncommitted();
            $proxy->disconnect();
            delay(sec(2));
            $proxy->reconnect();
            $producer->produceSync(new Producer\Record(value: 'after', topic: $topic));
            Assert::same($kafka->consume($consumer, 1)[0]->value ?? null, 'after');
        });
    }

    #[Test]
    public function newPartitionDoesNotWaitForOldFetch(): void
    {
        Kafka::connect(...Kafka::KAFKA_4_SEEDS)->test(static function (Kafka $kafka) {
            // The leader watches the whole group, including topics only a follower reads.
            $groupId = $kafka->groupId();
            $other = $kafka->topic();
            $kafka->producer()->produceSync(new Producer\Record(value: 'other', topic: $other));
            $leader = $kafka->groupConsumer(
                topics: $other,
                groupId: $groupId,
                client: $kafka->createClient(metadataMaxAge: ms(300)),
                heartbeatInterval: ms(200),
            );
            $kafka->consume($leader, 1);

            $topic = $kafka->topic();
            $kafka->producer()->produceSync(new Producer\Record(value: 'old', topic: $topic));
            $consumer = $kafka->groupConsumer(
                topics: $topic,
                groupId: $groupId,
                heartbeatInterval: ms(200),
                maxWait: sec(30),
            );
            Assert::same($kafka->consume($consumer, 1)[0]->value ?? null, 'old');
            $consumer->commitUncommitted();

            $response = $kafka->client->request(new Generated\CreatePartitionsRequest(
                topics: [new Generated\CreatePartitionsRequest\CreatePartitionsTopic(
                    name: $topic,
                    count: 2,
                    assignments: null,
                )],
                timeoutMs: 10_000,
                validateOnly: false,
            ));
            Assert::same($response->results[0]->errorCode ?? null, 0);
            $kafka->waitUntilTopicReady($topic, partitions: 2);
            $kafka->producer()->produceSync(new Producer\Record(value: 'new', topic: $topic, partition: 1));
            Assert::same($kafka->consume($consumer, 1, sec(5))[0]->value ?? null, 'new');
        });
    }

    #[Test]
    public function deletionRevokesTheLastPartition(): void
    {
        $log = new MemoryLog();
        Kafka::connect()->logger($log)->test(static function (Kafka $kafka) use ($log) {
            $topic = $kafka->topic();
            $kafka->producer()->produceSync(new Producer\Record(value: 'old', topic: $topic));
            $consumer = $kafka->groupConsumer(
                topics: $topic,
                client: $kafka->createClient(metadataMaxAge: ms(300)),
                heartbeatInterval: ms(200),
            );
            $records = $kafka->consume($consumer, 1);
            \assert($records !== []);
            $kafka->deleteTopic($topic);
            $kafka->poll(static fn() => $log->records('group started'))
                ->expecting('a generation without partitions')
                ->until(static fn(array $starts) => ($starts[1]->context['offsets'] ?? null) === [])
            ;
            $failure = thrown(static fn() => $consumer->commitRecords($records));
            Assert::instanceOf($failure, Exception\CommitRejected::class);

            $kafka->topic(name: $topic);
            $kafka->producer()->produceSync(new Producer\Record(value: 'back', topic: $topic));
            Assert::same($kafka->consume($consumer, 1)[0]->value ?? null, 'back');
        });
    }

    #[Test]
    public function smallFetchRotatesPartitions(): void
    {
        Kafka::connect(...Kafka::KAFKA_4_SEEDS)->test(static function (Kafka $kafka) {
            $topic = $kafka->topic(partitions: 2);
            $producer = $kafka->producer();

            foreach ([0, 1, 0, 1] as $partition) {
                $producer->produceSync(new Producer\Record(value: 'record', topic: $topic, partition: $partition));
            }

            $consumer = $kafka->client->createConsumer([$topic], new Consumer\Config(maxBytes: 1));
            $records = $kafka->consume($consumer, 2);
            Assert::count(array_unique(array_column($records, 'partition')), 2);
        });
    }
}
