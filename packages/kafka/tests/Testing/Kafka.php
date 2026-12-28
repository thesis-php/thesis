<?php

declare(strict_types=1);

namespace Thesis\Kafka\Testing;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Thesis\Async\Awaitable;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Kafka\Client;
use Thesis\Kafka\Compressor;
use Thesis\Kafka\Config;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Consumer\AutoOffsetReset;
use Thesis\Kafka\ConsumerSession;
use Thesis\Kafka\ConsumerSubscription;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Internal\Connection;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Internal\NegotiatedVersions;
use Thesis\Kafka\Producer;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Protocol\Errors;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\Protocol\Generated\CreateTopicsRequest\CreatableTopic\CreatableTopicConfig;
use Thesis\Kafka\Protocol\Generated\MetadataResponse\MetadataResponseTopic\MetadataResponsePartition;
use Time\Duration;
use function Thesis\Async\observe;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Async\timeoutOr;
use function Thesis\Time\sec;

/**
 * The test kit. A test gives its scenario to {@see test()}. The scenario gets
 * this object and asks it for topics and clients. When the scenario ends, the
 * kit closes the clients and deletes the topics.
 *
 * @internal
 */
final readonly class Kafka
{
    /**
     * @var non-empty-list<non-empty-string>
     */
    public const array SEEDS = [
        'kafka-1:9092',
        'kafka-2:9092',
        'kafka-3:9092',
    ];

    /**
     * @var non-empty-list<non-empty-string>
     */
    public const array KAFKA_4_SEEDS = [
        'kafka-4-standalone:9092',
    ];

    /**
     * Every connection to this broker can go through a proxy. See {@see proxiedClient()}.
     */
    public const string PROXIED_BROKER = 'kafka-proxied-standalone:9092';

    /**
     * The listener on port 9094 of the proxied broker advertises this port of 127.0.0.1.
     */
    private const int PROXIED_PORT = 19094;
    private const int DEFAULT_WAIT_SECONDS = 10;

    /**
     * A producer that waits for a silent broker still closes at the end of the scenario.
     */
    private const int PRODUCER_CLOSE_SECONDS = 5;

    /**
     * Runs the scenario on the main test cluster with the default settings. See {@see Setup::test()}.
     *
     * @param \Closure(self, Group): void $scenario
     * @throws \Throwable
     */
    public static function test(\Closure $scenario): void
    {
        self::connect()->test($scenario);
    }

    /**
     * Starts the settings of a run. Without seeds the run uses the main test cluster.
     *
     * @param non-empty-string ...$seeds
     */
    public static function connect(string ...$seeds): Setup
    {
        return new Setup($seeds === [] ? self::SEEDS : array_values($seeds));
    }

    /**
     * A data provider that runs one test on the main test cluster (Kafka 3.9)
     * and on the Kafka 4.x broker. The test gets a {@see Setup} and calls
     * test() on it. The name of the data set says which broker failed.
     *
     * @return array<non-empty-string, array{Setup}>
     */
    public static function versions(): array
    {
        return [
            'Kafka 3.9' => [self::connect()],
            'Kafka 4.x' => [self::connect(...self::KAFKA_4_SEEDS)],
        ];
    }

    /**
     * @param ?list<string> $topics null asks for all topics
     */
    public static function metadataRequest(?array $topics = null): Generated\MetadataRequest
    {
        return new Generated\MetadataRequest(
            topics: $topics === null ? null : array_map(
                static fn(string $topic) => new Generated\MetadataRequest\MetadataRequestTopic(
                    topicId: Uuid::fromString(Uuid::NIL),
                    name: $topic,
                ),
                $topics,
            ),
            allowAutoTopicCreation: false,
            includeClusterAuthorizedOperations: false,
            includeTopicAuthorizedOperations: false,
        );
    }

    /**
     * @internal only {@see Setup} creates the kit
     * @param Client $client the client of the run, started in $group
     * @param Group $group the group of the run: the clients, the proxies and the broken peers of the kit
     *     run their daemons in it
     */
    public function __construct(
        public Client $client,
        private Group $group,
        private Config $config,
        private Resources $resources,
        private LoggerInterface $logger,
    ) {}

    /**
     * Returns a unique topic name. The kit deletes a topic with this name at
     * the end. Use it for a topic that the scenario creates by itself.
     *
     * @return non-empty-string
     */
    public function topicName(): string
    {
        $topic = \sprintf('thesis-it-%s', bin2hex(random_bytes(6)));
        $this->resources->addTopic($topic);

        return $topic;
    }

    /**
     * Creates a topic and returns when every broker sees all its partitions
     * with a leader. Without a name the topic gets a unique name.
     *
     * @param positive-int $partitions
     * @param ?Duration $timeout how long to wait until every broker sees the topic, 10 s if null
     * @param array<non-empty-string, string> $configs topic configs, for example max.message.bytes
     * @param ?non-empty-string $name the kit deletes this topic at the end too
     * @param positive-int $replicas the replication factor, the main cluster has 3 brokers
     * @return non-empty-string
     */
    public function topic(
        int $partitions = 1,
        ?Duration $timeout = null,
        array $configs = [],
        ?string $name = null,
        int $replicas = 1,
    ): string {
        if ($name !== null) {
            $this->resources->addTopic($name);
        }

        $topic = $name ?? $this->topicName();

        $response = $this->client->request(
            new Generated\CreateTopicsRequest(
                topics: [
                    new Generated\CreateTopicsRequest\CreatableTopic(
                        name: $topic,
                        numPartitions: $partitions,
                        replicationFactor: $replicas,
                        assignments: [],
                        configs: array_map(
                            static fn(string $config, string $value) => new CreatableTopicConfig($config, $value),
                            array_keys($configs),
                            $configs,
                        ),
                    ),
                ],
                timeoutMs: self::DEFAULT_WAIT_SECONDS * 1000,
                validateOnly: false,
            ),
            sec(self::DEFAULT_WAIT_SECONDS),
        );

        $errorCode = $response->topics[0]->errorCode ?? null;

        if ($errorCode !== 0) {
            throw new KafkaRefused(\sprintf(
                "The broker did not create topic '%s': %s.",
                $topic,
                $errorCode === null ? 'no result' : (ErrorCode::tryFrom($errorCode)->name ?? $errorCode),
            ));
        }

        $this->waitUntilTopicReady($topic, $partitions, $timeout);

        return $topic;
    }

    /**
     * Deletes a topic. Use it only when the deletion is a part of the scenario.
     * The kit deletes the topics of the scenario by itself.
     *
     * @param non-empty-string $topic
     */
    public function deleteTopic(string $topic): void
    {
        $response = $this->client->request(
            new Generated\DeleteTopicsRequest(
                topics: [
                    new Generated\DeleteTopicsRequest\DeleteTopicState(
                        name: $topic,
                        topicId: Uuid::fromString(Uuid::NIL),
                    ),
                ],
                topicNames: [$topic],
                timeoutMs: self::DEFAULT_WAIT_SECONDS * 1000,
            ),
            sec(self::DEFAULT_WAIT_SECONDS),
        );

        $errorCode = $response->responses[0]->errorCode ?? null;

        if ($errorCode !== 0) {
            throw new KafkaRefused(\sprintf(
                "The broker did not delete topic '%s': %s.",
                $topic,
                $errorCode === null ? 'no result' : (ErrorCode::tryFrom($errorCode)->name ?? $errorCode),
            ));
        }

        $this->resources->removeTopic($topic);
    }

    /**
     * Moves the leader of a partition to another replica of it. The topic needs
     * two replicas or more. Returns when every broker sees the new leader.
     *
     * @param non-empty-string $topic
     * @param non-negative-int $partition
     * @return non-negative-int the id of the new leader
     */
    public function moveLeader(string $topic, int $partition = 0): int
    {
        $before = $this->waitUntilTopicReady($topic, $partition + 1);
        $metadata = self::partitionMetadata($before, $partition)
            ?? throw new KafkaRefused("No metadata of {$topic}-{$partition}.");

        $others = array_values(array_filter(
            $metadata->replicaNodes,
            static fn(int $replica) => $replica !== $metadata->leaderId,
        ));
        $leader = $others[0] ?? throw new KafkaRefused("{$topic}-{$partition} has no other replica.");
        \assert($leader >= 0);

        // The first replica is the preferred leader. The order changes, the
        // replicas stay the same, so the reassignment moves no data.
        $reassignment = $this->client->request(
            new Generated\AlterPartitionReassignmentsRequest(
                timeoutMs: self::DEFAULT_WAIT_SECONDS * 1000,
                allowReplicationFactorChange: false,
                topics: [
                    new Generated\AlterPartitionReassignmentsRequest\ReassignableTopic($topic, [
                        new Generated\AlterPartitionReassignmentsRequest\ReassignableTopic\ReassignablePartition(
                            partitionIndex: $partition,
                            replicas: [$leader, ...array_values(array_diff($metadata->replicaNodes, [$leader]))],
                        ),
                    ]),
                ],
            ),
            sec(self::DEFAULT_WAIT_SECONDS),
        );

        $errors = Errors::for($reassignment);

        if (!$errors->empty()) {
            throw new KafkaRefused((string) $errors);
        }

        $probe = $this->probe();
        $client = $this->client;

        // The controller can answer before the new order is applied. Then the
        // election does not move the leader yet, so ask again. The reassignment
        // can also elect the new leader itself. Then the election is not needed.
        $this->poll(static function () use ($client, $probe, $topic, $partition): array {
            $election = Errors::for($client->request(
                new Generated\ElectLeadersRequest(
                    electionType: 0, // the preferred replica
                    topicPartitions: [new Generated\ElectLeadersRequest\TopicPartitions($topic, [$partition])],
                    timeoutMs: self::DEFAULT_WAIT_SECONDS * 1000,
                ),
            ));

            $expected = [ErrorCode::ElectionNotNeeded, ErrorCode::PreferredLeaderNotAvailable];

            foreach ($election as $error) {
                if (!\in_array($error->code(), $expected, strict: true)) {
                    throw new KafkaRefused((string) $election);
                }
            }

            $leaders = [];

            foreach (array_keys($probe->metadata()->brokers) as $brokerId) {
                \assert($brokerId >= 0);

                $response = $probe->request(self::metadataRequest([$topic]), brokerId: $brokerId);
                $leaders[$brokerId] = self::partitionMetadata($response, $partition)->leaderId ?? -1;
            }

            return $leaders;
        })
            ->expecting("broker {$leader} as the leader of {$topic}-{$partition} on every broker")
            ->describedBy(static fn(array $leaders) => json_encode($leaders, JSON_THROW_ON_ERROR))
            ->until(static fn(array $leaders) => $leaders !== [] && array_values(array_unique($leaders)) === [$leader])
        ;

        return $leader;
    }

    /**
     * Deletes the records of a partition before the offset. The log of the
     * partition then starts at this offset.
     *
     * @param non-empty-string $topic
     * @param non-negative-int $partition
     * @param non-negative-int $offset not more than the end of the log
     */
    public function deleteRecords(string $topic, int $partition, int $offset): void
    {
        $probe = $this->probe();
        $limit = sec(self::DEFAULT_WAIT_SECONDS);

        // Only the leader of the partition deletes records.
        $leader = $probe->lookup([$topic], $limit)->topics[$topic]->partitions[$partition]->leader ?? -1;

        if ($leader < 0) {
            throw new KafkaRefused("{$topic}-{$partition} has no leader.");
        }

        $response = $probe->request(
            new Generated\DeleteRecordsRequest(
                topics: [
                    new Generated\DeleteRecordsRequest\DeleteRecordsTopic($topic, [
                        new Generated\DeleteRecordsRequest\DeleteRecordsTopic\DeleteRecordsPartition(
                            partitionIndex: $partition,
                            offset: $offset,
                        ),
                    ]),
                ],
                timeoutMs: self::DEFAULT_WAIT_SECONDS * 1000,
            ),
            $limit,
            brokerId: $leader,
        );

        $result = $response->topics[0]->partitions[0] ?? null;

        if ($result?->errorCode !== 0 || $result->lowWatermark !== $offset) {
            throw new KafkaRefused(\sprintf(
                'The broker did not delete the records of %s-%d before %d: %s.',
                $topic,
                $partition,
                $offset,
                $result === null ? 'no result' : (ErrorCode::tryFrom($result->errorCode)->name ?? $result->errorCode),
            ));
        }
    }

    /**
     * Commits an offset for a group that has no members, as an admin tool
     * does. The broker does not check the offset.
     *
     * @param non-empty-string $groupId
     * @param non-empty-string $topic
     * @param non-negative-int $partition
     * @param non-negative-int $offset
     */
    public function commitOffset(string $groupId, string $topic, int $partition, int $offset): void
    {
        $topicId = $this->probe()->lookup([$topic], sec(self::DEFAULT_WAIT_SECONDS))->topics[$topic]->topicId
            ?? Uuid::fromString(Uuid::NIL);

        $this->coordinatorRequest($groupId, new Generated\OffsetCommitRequest(
            groupId: $groupId,
            generationIdOrMemberEpoch: -1, // no generation: a commit from outside the group
            memberId: '',
            groupInstanceId: null,
            retentionTimeMs: -1,
            topics: [
                new Generated\OffsetCommitRequest\OffsetCommitRequestTopic(
                    name: $topic,
                    topicId: $topicId,
                    partitions: [
                        new Generated\OffsetCommitRequest\OffsetCommitRequestTopic\OffsetCommitRequestPartition(
                            partitionIndex: $partition,
                            committedOffset: $offset,
                            committedLeaderEpoch: -1,
                            committedMetadata: null,
                        ),
                    ],
                ),
            ],
        ));
    }

    /**
     * Returns the committed offset of a partition for a group, -1 when the
     * group has no committed offset for it.
     *
     * @param non-empty-string $groupId
     * @param non-empty-string $topic
     * @param non-negative-int $partition
     */
    public function committedOffset(string $groupId, string $topic, int $partition): int
    {
        $topicId = $this->probe()->lookup([$topic], sec(self::DEFAULT_WAIT_SECONDS))->topics[$topic]->topicId
            ?? Uuid::fromString(Uuid::NIL);

        $response = $this->coordinatorRequest($groupId, new Generated\OffsetFetchRequest(
            groupId: $groupId,
            topics: [
                new Generated\OffsetFetchRequest\OffsetFetchRequestTopic(name: $topic, partitionIndexes: [$partition]),
            ],
            groups: [
                new Generated\OffsetFetchRequest\OffsetFetchRequestGroup(
                    groupId: $groupId,
                    memberId: null,
                    memberEpoch: -1,
                    topics: [
                        new Generated\OffsetFetchRequest\OffsetFetchRequestGroup\OffsetFetchRequestTopics(
                            name: $topic,
                            topicId: $topicId,
                            partitionIndexes: [$partition],
                        ),
                    ],
                ),
            ],
            requireStable: false,
        ));

        foreach ($response->topics as $responseTopic) {
            foreach ($responseTopic->partitions as $responsePartition) {
                if ($responsePartition->partitionIndex === $partition) {
                    return $responsePartition->committedOffset;
                }
            }
        }

        foreach ($response->groups as $group) {
            foreach ($group->topics as $responseTopic) {
                foreach ($responseTopic->partitions as $responsePartition) {
                    if ($responsePartition->partitionIndex === $partition) {
                        return $responsePartition->committedOffset;
                    }
                }
            }
        }

        return -1;
    }

    /**
     * Returns the ids of the members of a group, as its coordinator sees them.
     *
     * @param non-empty-string $groupId
     * @return list<string>
     */
    public function groupMembers(string $groupId): array
    {
        return array_column($this->describeMembers($groupId), 'memberId');
    }

    /**
     * @param non-empty-string $groupId
     * @return list<Generated\DescribeGroupsResponse\DescribedGroup\DescribedGroupMember>
     */
    public function describeMembers(string $groupId): array
    {
        $response = $this->coordinatorRequest(
            $groupId,
            new Generated\DescribeGroupsRequest(groups: [$groupId], includeAuthorizedOperations: false),
        );

        return $response->groups[0]->members ?? [];
    }

    /**
     * Creates a producer. The kit closes it at the end with a time limit of 5 s.
     *
     * @param ?Client $client the client of the producer, the client of the run by default
     */
    public function producer(Producer\Config $config = new Producer\Config(), ?Client $client = null): Producer
    {
        $producer = ($client ?? $this->client)->createProducer($config);
        $this->resources->addCloser(
            'producer',
            static fn() => timeout(sec(self::PRODUCER_CLOSE_SECONDS), $producer->close(...)),
        );

        return $producer;
    }

    /**
     * Listens at the address advertised by the proxied broker.
     */
    public function brokerProxy(): Proxy
    {
        return $this->proxy(new Config\Endpoint('kafka-proxied-standalone', 9094), self::PROXIED_PORT);
    }

    /**
     * Starts a proxy to the broker {@see PROXIED_BROKER} and a client whose every connection goes through
     * this proxy: the broker advertises the port of the proxy. Run the scenario on {@see PROXIED_BROKER}.
     *
     * @param ?Duration $requestTimeout the request timeout of the client, 30 s if null
     * @param ?Duration $metadataMaxAge the interval between metadata refreshes, 5 min if null
     * @return array{Proxy, Client}
     */
    public function proxiedClient(?Duration $requestTimeout = null, ?Duration $metadataMaxAge = null): array
    {
        $proxy = $this->brokerProxy();
        $client = $this->createClient(
            seeds: [$proxy->endpoint],
            metadataMaxAge: $metadataMaxAge,
            requestTimeout: $requestTimeout,
        );

        return [$proxy, $client];
    }

    /**
     * Creates a producer on a client of {@see proxiedClient()}. Run the scenario on {@see PROXIED_BROKER}.
     *
     * @param ?Duration $requestTimeout the request timeout of the client of the producer
     * @return array{Proxy, Producer}
     */
    public function proxiedProducer(
        Producer\Config $config = new Producer\Config(),
        ?Duration $requestTimeout = null,
    ): array {
        [$proxy, $client] = $this->proxiedClient($requestTimeout);

        return [$proxy, $this->producer($config, client: $client)];
    }

    /**
     * Creates a direct consumer on a client of {@see proxiedClient()}. Run the scenario on {@see PROXIED_BROKER}.
     *
     * @param non-empty-string|non-empty-list<non-empty-string> $topics
     * @param ?Duration $requestTimeout the request timeout of the client of the consumer
     * @return array{Proxy, Consumer}
     */
    public function proxiedConsumer(
        string|array $topics,
        Consumer\Config $config = new Consumer\Config(),
        ?Duration $requestTimeout = null,
    ): array {
        [$proxy, $client] = $this->proxiedClient($requestTimeout);

        return [$proxy, $this->directConsumer($topics, $config, client: $client)];
    }

    /**
     * Creates a group consumer on a client of {@see proxiedClient()}, so the connection to the group coordinator
     * goes through the proxy too. Run the scenario on {@see PROXIED_BROKER}.
     *
     * @param non-empty-string|non-empty-list<non-empty-string> $topics
     * @param ?Duration $requestTimeout the request timeout of the client of the consumer
     * @param ?non-empty-string $groupId null means a new unique group
     * @return array{Proxy, Consumer}
     */
    public function proxiedGroupConsumer(
        string|array $topics,
        ?Duration $requestTimeout = null,
        ?Duration $sessionTimeout = null,
        ?Duration $heartbeatInterval = null,
        ?string $groupId = null,
    ): array {
        [$proxy, $client] = $this->proxiedClient($requestTimeout);

        return [$proxy, $this->groupConsumer(
            $topics,
            $groupId,
            client: $client,
            sessionTimeout: $sessionTimeout,
            heartbeatInterval: $heartbeatInterval,
        )];
    }

    /**
     * Creates a consumer without a group. The kit closes it at the end.
     *
     * @param non-empty-string|non-empty-list<non-empty-string> $topics
     * @param ?Client $client the client of the consumer, the client of the run by default
     */
    public function directConsumer(
        string|array $topics,
        Consumer\Config $config = new Consumer\Config(),
        ?Client $client = null,
    ): Consumer {
        if ($config->group !== null) {
            throw new \InvalidArgumentException('A direct consumer has no group. Use groupConsumer().');
        }

        $consumer = ($client ?? $this->client)->createConsumer($topics, $config);
        $this->resources->addCloser('direct consumer', $consumer->close(...));

        return $consumer;
    }

    /**
     * Creates a group consumer with the config of {@see groupConfig()}. The kit closes it at the end.
     *
     * @param non-empty-string|non-empty-list<non-empty-string> $topics
     * @param ?non-empty-string $groupId null means a new unique group
     * @param ?Client $client the client of the consumer, the client of the run by default
     */
    public function groupConsumer(
        string|array $topics,
        ?string $groupId = null,
        bool $autocommit = false,
        ?Duration $autocommitInterval = null,
        ?Client $client = null,
        ?Duration $rebalanceTimeout = null,
        ?Duration $sessionTimeout = null,
        ?Duration $heartbeatInterval = null,
        ?Duration $maxWait = null,
        AutoOffsetReset $autoOffsetReset = AutoOffsetReset::Earliest,
        ?Compressor\Registry $decompressors = null,
    ): Consumer {
        $consumer = ($client ?? $this->client)->createConsumer($topics, $this->groupConfig(
            groupId: $groupId,
            autocommit: $autocommit,
            autocommitInterval: $autocommitInterval,
            rebalanceTimeout: $rebalanceTimeout,
            sessionTimeout: $sessionTimeout,
            heartbeatInterval: $heartbeatInterval,
            maxWait: $maxWait,
            autoOffsetReset: $autoOffsetReset,
            decompressors: $decompressors,
        ));
        $this->resources->addCloser('group consumer', $consumer->close(...));

        return $consumer;
    }

    /**
     * Returns the consumer config of {@see groupConsumer()}: the earliest
     * offset by default and short session timeouts. Use it for {@see subscribe()} with a group.
     *
     * @param ?non-empty-string $groupId null means a new unique group
     * @param ?Duration $rebalanceTimeout 6 s if null
     * @param ?Duration $sessionTimeout 6 s if null, the minimum of the main cluster
     * @param ?Duration $heartbeatInterval 1 s if null
     * @param ?Duration $maxWait how long a fetch waits for records, the default of the consumer config if null
     * @param AutoOffsetReset $autoOffsetReset where to start without a committed offset, and after an offset
     *     out of range
     * @param ?Compressor\Registry $decompressors the codecs that the consumer can read, all available if null
     */
    public function groupConfig(
        ?string $groupId = null,
        bool $autocommit = false,
        ?Duration $autocommitInterval = null,
        ?Duration $rebalanceTimeout = null,
        ?Duration $sessionTimeout = null,
        ?Duration $heartbeatInterval = null,
        ?Duration $maxWait = null,
        AutoOffsetReset $autoOffsetReset = AutoOffsetReset::Earliest,
        ?Compressor\Registry $decompressors = null,
    ): Consumer\Config {
        return new Consumer\Config(
            decompressors: $decompressors,
            maxWait: $maxWait,
            autoOffsetReset: $autoOffsetReset,
            group: new Consumer\GroupConfig(
                groupId: $groupId ?? $this->groupId(),
                sessionTimeout: $sessionTimeout ?? sec(6),
                heartbeatInterval: $heartbeatInterval ?? sec(1),
                autocommitInterval: $autocommitInterval,
                rebalanceTimeout: $rebalanceTimeout ?? sec(6),
                autocommit: $autocommit,
            ),
        );
    }

    /**
     * @return non-empty-string
     */
    public function groupId(): string
    {
        return \sprintf('thesis-group-%s', bin2hex(random_bytes(6)));
    }

    /**
     * Returns the version of the API that the client uses with a broker of
     * the run, or null when the broker does not support the API. It asks the
     * broker for its versions and negotiates them as a connection does.
     *
     * @return ?non-negative-int
     */
    public function negotiatedVersion(Generated\ApiKey $apiKey): ?int
    {
        $response = $this->client->request(
            new Generated\ApiVersionsRequest(
                clientSoftwareName: 'thesis-kafka-tests',
                clientSoftwareVersion: 'dev',
            ),
            sec(self::DEFAULT_WAIT_SECONDS),
        );

        $versions = new NegotiatedVersions();
        $versions->seed(...$response->apiKeys);

        return $versions->versionOf($apiKey);
    }

    /**
     * Starts {@see Client::consume()}. The kit closes the subscription at the end.
     *
     * @param non-empty-string|non-empty-list<non-empty-string> $topics
     * @param callable(non-empty-list<Consumer\Record>, ConsumerSession): void $handler
     */
    public function subscribe(
        string|array $topics,
        callable $handler,
        Consumer\Config $config = new Consumer\Config(),
    ): ConsumerSubscription {
        $subscription = $this->client->consume($topics, $handler, $config);
        $this->resources->addCloser('subscription', static function () use ($subscription): void {
            try {
                $subscription->close();
            } catch (\Throwable) {
                // close() throws the error of the handler again. The scenario gets this error from join().
            }
        });

        return $subscription;
    }

    /**
     * Creates one more client with other settings and starts it in the group of the run. Without seeds it uses
     * the seeds of the run. It logs to the logger of the run. The kit stops the client at the end.
     *
     * @param list<Config\Endpoint> $seeds
     * @param ?Duration $metadataMaxAge the interval between metadata refreshes, 5 min if null
     * @param ?Duration $connectTimeout 5 s if null
     * @param ?Duration $requestTimeout 30 s if null
     * @throws Exception if the client fails to start
     */
    public function createClient(
        array $seeds = [],
        ?Duration $metadataMaxAge = null,
        ?Duration $connectTimeout = null,
        ?Duration $requestTimeout = null,
    ): Client {
        $config = $this->clientConfig($seeds, $metadataMaxAge, $connectTimeout, $requestTimeout);
        $client = new Client($config, $this->logger);
        $client->start($this->group);
        $this->resources->addCloser('client', $client->stop(...));

        return $client;
    }

    /**
     * Starts a TCP proxy to the first seed broker, or to the upstream. A client
     * that uses the endpoint of the proxy loses the broker when the proxy is
     * closed. The kit closes the proxy at the end.
     *
     * A client learns the brokers from the metadata at its start, so a proxy to the main cluster is only
     * on the path of the bootstrap. To put every connection behind a proxy, use {@see proxiedClient()}.
     *
     * @param ?Config\Endpoint $upstream the first seed broker by default
     * @param int<0, 65535> $port the local port of the proxy, 0 is a free port
     */
    public function proxy(?Config\Endpoint $upstream = null, int $port = 0): Proxy
    {
        $proxy = Proxy::start($this->group, $upstream ?? $this->config->seeds[0], $port);
        $this->resources->addCloser('proxy', $proxy->close(...));

        return $proxy;
    }

    /**
     * Starts a TCP server that accepts connections and then fails as the
     * fault says. It does not speak the Kafka protocol. The kit closes the
     * server at the end.
     *
     * A client cannot start on a broken peer: it loads no metadata from it. Send requests to the peer through
     * {@see cluster()} with the endpoint of the peer as the seed.
     */
    public function brokenPeer(PeerFault $fault): BrokenPeer
    {
        $peer = BrokenPeer::start($this->group, $fault);
        $this->resources->addCloser('broken peer', $peer->close(...));

        return $peer;
    }

    /**
     * Runs the step and waits until every task that the step has started has ended: its own tasks, the daemons
     * that it has started in the group of a client (the readers of the connections, the metadata refresh,
     * the loops of a consumer) and the tasks that those start later. Returns the tasks that are left,
     * so the result is an empty list. The tasks of other code that run at the same time count too.
     *
     * @param \Closure(): void $step
     * @return list<non-empty-string> the names of the tasks with their ids and where they were created
     * @throws WaitTimedOut if a task is left after 10 s
     */
    public function tasksLeftAfter(\Closure $step): array
    {
        $watch = new TaskWatch();

        return observe($watch->dispatcher, function () use ($step, $watch): array {
            try {
                $step();
            } finally {
                $watch->stopWatchingNewTasks();
            }

            return $this->poll(static fn() => array_values($watch->alive))
                ->expecting('no task left')
                ->describedBy(static fn(array $tasks) => \sprintf('tasks [%s]', implode(', ', $tasks)))
                ->until(static fn(array $tasks) => $tasks === [])
            ;
        });
    }

    /**
     * Creates the internal cluster of the library in the group of the run. Unlike a client, it sends
     * a request without loading the metadata first, so it can talk to a {@see BrokenPeer}, and it knows
     * only its seeds until a request loads the metadata. The kit closes it at the end.
     *
     * @param list<non-empty-string> $preloadTopics
     * @param list<Config\Endpoint> $seeds the seeds of the run if empty
     * @param ?Duration $connectTimeout 5 s if null
     * @param ?Duration $requestTimeout 30 s if null
     */
    public function cluster(
        array $preloadTopics = [],
        array $seeds = [],
        ?Duration $connectTimeout = null,
        ?Duration $requestTimeout = null,
    ): Cluster {
        $cluster = new Cluster(
            group: $this->group,
            config: $this->clientConfig(
                seeds: $seeds,
                connectTimeout: $connectTimeout,
                requestTimeout: $requestTimeout,
                preloadTopics: $preloadTopics,
            ),
            logger: new ContextLogger($this->logger),
        );
        $this->resources->addCloser('cluster', $cluster->close(...));

        return $cluster;
    }

    /**
     * Opens a raw connection to the first seed broker. Its reader is a daemon of the group of the run.
     */
    public function connection(): Connection
    {
        $connection = timeout(
            sec(self::DEFAULT_WAIT_SECONDS),
            fn() => Connection::open($this->group, $this->config, $this->config->seeds[0], ContextLogger::null()),
        );
        $this->resources->addCloser('connection', $connection->close(...));

        return $connection;
    }

    /**
     * Reads from the consumer until it gives at least $count records and returns all records that it read.
     * It stops after the batch that gives enough records: that batch is processed, so autocommit can commit it,
     * and the next batches stay in the buffer of the consumer for the next read.
     *
     * @param positive-int $count
     * @param ?Duration $timeout 10 s if null
     * @return list<Consumer\Record>
     * @throws WaitTimedOut if the consumer gives fewer records within the time limit
     */
    public function consume(Consumer $consumer, int $count, ?Duration $timeout = null): array
    {
        $timeout ??= sec(self::DEFAULT_WAIT_SECONDS);

        /** @var list<Consumer\Record> */
        $records = [];

        $enough = timeoutOr($timeout, static function (Group $group) use ($consumer, $count, &$records) {
            /** @var Deferred<bool> */
            $done = new Deferred();
            /** @var Deferred<null> */
            $cancelling = new Deferred();

            // A break would leave the last batch unprocessed, so the daemon is cancelled when this body returns.
            // Until then it waits under shield(): the iteration goes on only after the cancellation has come,
            // processes the last batch and leaves the next one in the buffer.
            $group->daemon(static function () use ($consumer, $count, $done, $cancelling, &$records): void {
                try {
                    foreach ($consumer->consume() as $batch) {
                        $records = [...$records, ...$batch];

                        if (\count($records) >= $count && !$done->isDone) {
                            $done->complete(true);
                            shield($cancelling->await(...));
                        }
                    }
                } finally {
                    if (!$done->isDone) {
                        $done->complete(false);
                    }
                }
            });

            try {
                return $done->await();
            } finally {
                $cancelling->complete(null);
            }
        }, default: false);

        if (!$enough) {
            throw new WaitTimedOut(\sprintf('%d records', $count), self::describeRecords($records), $timeout);
        }

        return $records;
    }

    /**
     * Waits for the result of a record that {@see Producer::produce()} has handed over.
     *
     * @param Awaitable<Producer\Produced> $result an awaitable that produce() returned
     * @param ?Duration $within the time limit, 10 s if null
     * @throws \Throwable the error of the record
     */
    public function await(Awaitable $result, ?Duration $within = null): Producer\Produced
    {
        return timeout($within ?? sec(self::DEFAULT_WAIT_SECONDS), $result->await(...));
    }

    /**
     * Waits for the result of a record and returns its error, or null if the broker has acknowledged the record.
     *
     * @param Awaitable<Producer\Produced> $result an awaitable that produce() returned
     */
    public function errorOf(Awaitable $result): ?\Throwable
    {
        try {
            $this->await($result);

            return null;
        } catch (\Throwable $error) {
            return $error;
        }
    }

    /**
     * Tells whether a record has a result, without waiting for it.
     *
     * @param Awaitable<Producer\Produced> $result an awaitable that produce() returned
     */
    public function isDone(Awaitable $result): bool
    {
        // The interface has only await(): the producer gives a Deferred, which tells whether it is done.
        \assert($result instanceof Deferred, 'produce() returned an awaitable that is not a Deferred.');

        return $result->isDone;
    }

    /**
     * Starts a wait with a time limit, 10 s by default. The probe runs in a task that the time limit cancels.
     * Finish the chain with {@see Poll::until()}.
     *
     * @template T
     * @param \Closure(): T $probe
     * @return Poll<T>
     */
    public function poll(\Closure $probe): Poll
    {
        return new Poll($probe);
    }

    /**
     * Waits until every broker sees all partitions of the topic with a leader.
     * Use it for a topic that the scenario creates by itself.
     * Returns the metadata response of one broker.
     *
     * @param positive-int $partitions
     * @param ?Duration $timeout 10 s if null
     */
    public function waitUntilTopicReady(
        string $topic,
        int $partitions = 1,
        ?Duration $timeout = null,
    ): Generated\MetadataResponse {
        $probe = $this->probe();

        $ask = static function () use ($probe, $topic): array {
            $responses = [];

            foreach (array_keys($probe->metadata()->brokers) as $brokerId) {
                \assert($brokerId >= 0);

                try {
                    $responses[$brokerId] = $probe->request(self::metadataRequest([$topic]), brokerId: $brokerId);
                } catch (Exception $exception) {
                    $responses[$brokerId] = $exception->getMessage();
                }
            }

            return $responses;
        };

        $responses = $this->poll($ask)
            ->expecting("topic '{$topic}' with {$partitions} partitions and a leader for each on every broker")
            ->within($timeout ?? sec(self::DEFAULT_WAIT_SECONDS))
            ->describedBy(static fn(array $responses) => implode(', ', array_map(
                static fn(int $brokerId, ?string $state) => \sprintf('broker %d: %s', $brokerId, $state ?? 'ready'),
                array_keys($responses),
                self::topicStates($responses, $topic, $partitions),
            )))
            // Every broker has answered, and each answer has the topic ready.
            ->until(static fn(array $responses) => array_values(array_unique(
                self::topicStates($responses, $topic, $partitions),
            )) === [null])
        ;

        $response = reset($responses);
        \assert($response instanceof Generated\MetadataResponse);

        return $response;
    }

    /**
     * The broker does not sort the partitions of a topic by index.
     */
    private static function partitionMetadata(
        Generated\MetadataResponse $response,
        int $partition,
    ): ?MetadataResponsePartition {
        foreach ($response->topics[0]->partitions ?? [] as $candidate) {
            if ($candidate->partitionIndex === $partition) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param list<Consumer\Record> $records
     */
    private static function describeRecords(array $records): string
    {
        return \sprintf(
            '%d records [%s]',
            \count($records),
            implode(', ', array_map(
                static fn(Consumer\Record $record) => "{$record->topic}-{$record->partition}@{$record->offset}",
                $records,
            )),
        );
    }

    /**
     * @param array<int, Generated\MetadataResponse|string> $responses
     * @param positive-int $partitions
     * @return array<int, ?string> null when the topic is ready on this broker
     */
    private static function topicStates(array $responses, string $topic, int $partitions): array
    {
        return array_map(
            static fn(Generated\MetadataResponse|string $response) => \is_string($response)
                ? $response
                : self::topicState($response, $topic, $partitions),
            $responses,
        );
    }

    /**
     * @param positive-int $partitions
     * @return ?non-empty-string null when the topic is ready
     */
    private static function topicState(Generated\MetadataResponse $response, string $topic, int $partitions): ?string
    {
        $metadata = null;

        foreach ($response->topics as $candidate) {
            if ($candidate->name === $topic) {
                $metadata = $candidate;
            }
        }

        if ($metadata === null) {
            return 'no topic';
        }

        if ($metadata->errorCode !== 0) {
            return ErrorCode::tryFrom($metadata->errorCode)->name ?? "error {$metadata->errorCode}";
        }

        $ready = array_filter(
            $metadata->partitions,
            static fn(MetadataResponsePartition $partition) => $partition->errorCode === 0 && $partition->leaderId >= 0,
        );

        if (\count($ready) < $partitions) {
            return \sprintf('%d of %d partitions with a leader', \count($ready), $partitions);
        }

        return null;
    }

    /**
     * @param list<Config\Endpoint> $seeds the seeds of the run if empty
     * @param list<non-empty-string> $preloadTopics
     */
    private function clientConfig(
        array $seeds = [],
        ?Duration $metadataMaxAge = null,
        ?Duration $connectTimeout = null,
        ?Duration $requestTimeout = null,
        array $preloadTopics = [],
    ): Config {
        return new Config(
            seeds: $seeds === [] ? $this->config->seeds : $seeds,
            connectTimeout: $connectTimeout,
            requestTimeout: $requestTimeout,
            tls: $this->config->tls,
            sasl: $this->config->sasl,
            preloadTopics: $preloadTopics,
            metadataMaxAge: $metadataMaxAge,
        );
    }

    /**
     * Asks single brokers, because the public client cannot choose a broker.
     */
    private function probe(): Cluster
    {
        return $this->resources->probe(
            fn() => new Cluster($this->group, $this->config, ContextLogger::null()),
        );
    }

    /**
     * Sends a request to the coordinator of the group and returns a response without errors. While the group
     * has no coordinator, or the coordinator loads the group or has moved, it asks again.
     *
     * @template T of Generated\Response
     * @param non-empty-string $groupId
     * @param Generated\Request<T> $request
     * @return T
     * @throws KafkaRefused if the response has another error
     */
    private function coordinatorRequest(string $groupId, Generated\Request $request): Generated\Response
    {
        $probe = $this->probe();

        $answer = $this
            ->poll(static function () use ($probe, $groupId, $request) {
                $found = $probe->request(new Generated\FindCoordinatorRequest(
                    key: $groupId,
                    keyType: 0, // a consumer group
                    coordinatorKeys: [$groupId],
                ));

                if (!Errors::for($found)->empty()) {
                    return Errors::for($found);
                }

                $coordinator = $found->coordinators[0]->nodeId ?? $found->nodeId;
                \assert($coordinator >= 0);

                // The coordinator may be a broker that the probe has not learned yet.
                $probe->metadata();
                $response = $probe->request($request, brokerId: $coordinator);
                $errors = Errors::for($response);

                foreach ($errors as $error) {
                    if (!$error->code()->retriable()) {
                        throw new KafkaRefused((string) $errors);
                    }
                }

                return $errors->empty() ? $response : $errors;
            })
            ->expecting("an answer of the coordinator of group '{$groupId}'")
            ->describedBy(static fn(Errors|Generated\Response $answer) => $answer instanceof Errors ? "{$answer}" : '')
            ->until(static fn(Errors|Generated\Response $answer) => $answer instanceof Generated\Response)
        ;
        \assert(!$answer instanceof Errors);

        return $answer;
    }
}
