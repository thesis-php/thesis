<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal;

use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Thesis\Async\Group;
use Thesis\Async\Once;
use Thesis\Async\Task;
use Thesis\Kafka\Config;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Exception\AllBrokersFailed;
use Thesis\Kafka\Exception\ConnectionClosed;
use Thesis\Kafka\Exception\NoAvailableController;
use Thesis\Kafka\Exception\ProtocolError;
use Thesis\Kafka\Exception\RequestTimedOut;
use Thesis\Kafka\Exception\UnknownBroker;
use Thesis\Kafka\Exception\UnknownTopic;
use Thesis\Kafka\Internal\Cluster\Metadata;
use Thesis\Kafka\NetworkException;
use Thesis\Kafka\Protocol\Error;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Protocol\Errors;
use Thesis\Kafka\Protocol\Generated;
use Time\Duration;
use function Thesis\Async\delay;

/**
 * The brokers of a cluster and its metadata. Sends a request to the broker that can answer it.
 * Each request with its retries has a time limit, {@see Config::$requestTimeout} by default.
 * A cancelled caller only stops waiting.
 *
 * @internal
 */
final class Cluster implements MetadataProvider
{
    /**
     * @var non-empty-list<Cluster\Broker>
     */
    private readonly array $seeds;

    /**
     * @var array<int, Cluster\Broker>
     */
    private array $brokers = [];

    /**
     * The current controller's broker ID, or -1 when the cluster has
     * no elected controller right now (mid-election). Kept in sync
     * with the last MetadataResponse.
     */
    private int $controllerId = -1;

    /**
     * @var list<string>
     */
    public array $watchedTopics = [];

    private ?Metadata $metadata = null;

    /**
     * @var ?Task<never>
     */
    private ?Task $refresher = null;

    private bool $closed = false;

    /**
     * Lookups that are in flight, by topic. Concurrent lookups of one topic share one of them.
     *
     * @var array<non-empty-string, Once<Metadata>>
     */
    private array $lookups = [];

    /**
     * The number of the last metadata request sent.
     *
     * @var non-negative-int
     */
    private int $metadataRequests = 0;

    /**
     * The number of the metadata request whose answer is in the cache, by topic.
     * An answer to an older request does not replace it.
     *
     * @var array<non-empty-string, positive-int>
     */
    private array $topicAnswers = [];

    /**
     * @param Group $group the group of the client: it runs the readers of the connections and the metadata refresh
     */
    public function __construct(
        private readonly Group $group,
        private readonly Config $config,
        private readonly ContextLogger $logger,
    ) {
        $this->seeds = array_map(
            fn(int $index, Config\Endpoint $endpoint) => $this->broker(Cluster\NodeId::unknown($index), $endpoint),
            array_keys($config->seeds),
            $config->seeds,
        );
    }

    public function topic(string $topic): Metadata\TopicMetadata
    {
        $cached = $this->metadata->topics[$topic] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        // The first caller looks the topic up, the others wait for it. When that caller is cancelled,
        // another waiting caller looks the topic up.
        $lookup = $this->lookups[$topic] ??= new Once(
            function () use ($topic) {
                try {
                    return $this->lookup([$topic]);
                } finally {
                    unset($this->lookups[$topic]);
                }
            },
            retryOnCancel: true,
        );

        return $lookup->await()->topics[$topic] ?? throw new UnknownTopic($topic);
    }

    /**
     * Refreshes the metadata of the topics. A broker that does not know a new
     * topic yet answers with a retriable error, so the request is sent again
     * with a backoff, up to the attempts of {@see Retry\Operation}. A topic that
     * is still missing after that is not in the result.
     *
     * @param list<string> $topics
     * @param ?Duration $timeout {@see Config::$requestTimeout} if null
     * @param bool $allowMissing accept a deleted topic without waiting for it to appear
     * @throws ProtocolError a topic has an error that cannot be retried
     * @throws RequestTimedOut
     * @throws Exception
     */
    public function lookup(array $topics, ?Duration $timeout = null, bool $allowMissing = false): Metadata
    {
        $response = $this->request(
            request: $this->createMetadataRequest($topics),
            timeout: $timeout,
            retry: new Retry\Operation(
                static fn(Generated\MetadataResponse $response) => self::topicError($response, $topics, $allowMissing),
                // @infection-ignore-all
                logger: $this->logger->with([
                    'component' => 'retry',
                    'operation' => 'metadata',
                    'topics' => implode(', ', $topics),
                ]),
            ),
        );

        $errors = array_values(array_filter(
            Errors::for($response)->errors,
            static fn(Error $error) => $error instanceof Error\TopicError
                && \in_array($error->topic, $topics, true)
                && !$error->code()->retriable(),
        ));

        if ($errors !== []) {
            throw new ProtocolError(new Errors($errors));
        }

        \assert($this->metadata !== null);

        return $this->metadata;
    }

    /**
     * @param ?Duration $timeout {@see Config::$requestTimeout} if null
     * @throws RequestTimedOut
     * @throws Exception
     */
    public function metadata(?Duration $timeout = null): Metadata
    {
        return $this->metadata ?? $this->refreshMetadata(timeout: $timeout);
    }

    /**
     * @template T of Generated\Response
     * @param Generated\Request<T> $request
     * @param ?Duration $timeout the time limit of the request with its retries, {@see Config::$requestTimeout} if null
     * @param ?non-negative-int $brokerId
     * @param ?Retry\Operation<T> $retry
     * @return ($reply is Connection\Reply::Expected ? T : null)
     * @throws RequestTimedOut if the time limit ends first
     * @throws Exception
     */
    public function request(// @phpstan-ignore return.unusedType
        Generated\Request $request,
        ?Duration $timeout = null,
        Connection\Reply $reply = Connection\Reply::Expected,
        ?int $brokerId = null,
        ?Retry\Operation $retry = null,
    ): mixed {
        if ($reply === Connection\Reply::None && $retry !== null) {
            throw new \LogicException('Retry cannot be set with Reply::None.');
        }

        $this->ensureOpen();
        $this->refresher ??= $this->group->daemon($this->refreshPeriodically(...), label: 'kafka metadata refresh');

        return RequestLimit::run($timeout ?? $this->config->requestTimeout, function (RequestLimit $limit) use (
            $request,
            $reply,
            $brokerId,
            $retry,
        ) {
            /** @var \Closure(): T */
            $call = fn() => $this->doRequest($request, $limit, $reply, $brokerId);

            return $retry === null ? $call() : $retry->run($call);
        });
    }

    public function closeConnections(Connection\Kind $kind): void
    {
        foreach ($this->brokers as $broker) {
            $broker->closeConnection($kind);
        }
    }

    /**
     * Closes the connections. The requests that wait for an answer fail with {@see ConnectionClosed}.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->refresher?->cancel();

        $brokers = [...$this->brokers, ...$this->seeds];
        $this->brokers = [];

        foreach ($brokers as $broker) {
            $broker->close();
        }
    }

    /**
     * @param ?list<string> $topics
     * @param ?Duration $timeout {@see Config::$requestTimeout} if null
     * @throws RequestTimedOut
     * @throws Exception
     */
    public function refreshMetadata(?array $topics = null, ?Duration $timeout = null): Metadata
    {
        $this->ensureOpen();

        return RequestLimit::run($timeout ?? $this->config->requestTimeout, function (RequestLimit $limit) use ($topics) {
            $this->doMetadataRequest($this->createMetadataRequest($topics ?? []), $limit);

            return $this->metadata;
        });
    }

    /**
     * @template T of Generated\Response
     * @param Generated\Request<T> $request
     * @param ?non-negative-int $brokerId
     * @return ($reply is Connection\Reply::Expected ? T : null)
     * @throws Exception
     */
    private function doRequest(
        Generated\Request $request,
        RequestLimit $limit,
        Connection\Reply $reply,
        ?int $brokerId,
    ): mixed {
        // close() may have come during the delay before a retry.
        $this->ensureOpen();

        if ($brokerId !== null) {
            $broker = $this->brokers[$brokerId] ?? throw new UnknownBroker($brokerId);

            return $broker->request($request, $reply, $limit);
        }

        // Metadata is special: it both feeds and uses the broker set,
        // so it bypasses the normal routing and goes through the
        // dedicated refresh path below.
        if ($request instanceof Generated\MetadataRequest) {
            return $this->doMetadataRequest($request, $limit); // @phpstan-ignore return.type
        }

        if ($request->apiKey()->requiresAnyListener(Generated\Listener::Controller)) {
            return $this->doControllerRequest($request, $limit);
        }

        return $this->doBrokerRequest($request, $limit, $reply);
    }

    /**
     * @throws Exception
     * @phpstan-assert !null $this->metadata
     */
    private function doMetadataRequest(
        Generated\MetadataRequest $request,
        RequestLimit $limit,
    ): Generated\MetadataResponse {
        $number = ++$this->metadataRequests;

        /** @var Generated\MetadataResponse */
        $response = $this->doBrokerRequest($request, $limit);

        // Most MetadataResponse error codes are per-topic or
        // per-partition and don't invalidate the response as a
        // whole — a missing leader for one partition doesn't make
        // the broker list wrong. We only bail out on a top-level
        // error code. per-topic and per-partition errors stay in
        // the response for the caller (Producer/Consumer) to react to.
        if ($response->errorCode !== 0) {
            throw new ProtocolError(Errors::for($response));
        }

        $this->discover($response);
        $this->createMetadataSnapshot($response, $number);

        return $response;
    }

    /**
     * @template T of Generated\Response
     * @param Generated\Request<T> $request
     * @return T
     * @throws Exception
     */
    private function doControllerRequest(Generated\Request $request, RequestLimit $limit): Generated\Response
    {
        // Only two attempts: first with whatever controllerId we currently
        // believe, second after a forced metadata refresh. Anything
        // beyond two attempts in a tight loop suggests a real cluster
        // issue (no controller elected, repeated split-brain) and is
        // not something blind retry can fix.
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            if ($this->controllerId === -1) {
                $this->doMetadataRequest(
                    new Generated\MetadataRequest(
                        topics: [],
                        allowAutoTopicCreation: false,
                        includeClusterAuthorizedOperations: false,
                        includeTopicAuthorizedOperations: false,
                    ),
                    $limit,
                );
            }

            if ($this->controllerId === -1) {
                // @infection-ignore-all
                $this->logger->warning('no controller elected', [
                    'error' => ErrorCode::NotController->name,
                ]);

                // Refresh completed but cluster has no controller right now (mid-election).
                throw new NoAvailableController('No controller elected: maybe cluster is in mid-election?');
            }

            $controller = $this->brokers[$this->controllerId] ?? null;

            if ($controller === null) {
                $this->controllerId = -1;

                continue;
            }

            $response = $controller->request($request, limit: $limit);

            // NOT_CONTROLLER means the broker we picked thinks it isn't
            // the controller anymore. Could be a re-election between
            // our last metadata refresh and now. Force a refresh and
            // retry again.
            if (Errors::for($response)->has(ErrorCode::NotController)) {
                $this->controllerId = -1;

                continue;
            }

            return $response;
        }

        // @infection-ignore-all
        $this->logger->warning('controller unavailable, retries exhausted', [
            'error' => ErrorCode::NotController->name,
        ]);

        throw new NoAvailableController('Controller keeps changing, exhausted retries.');
    }

    /**
     * @template T of Generated\Response
     * @param Generated\Request<T> $request
     * @return ($reply is Connection\Reply::Expected ? T : null)
     * @throws Exception
     */
    private function doBrokerRequest(
        Generated\Request $request,
        RequestLimit $limit,
        Connection\Reply $reply = Connection\Reply::Expected,
    ): mixed {
        $errors = [];

        foreach ($this->candidates() as $broker) {
            try {
                return $broker->request($request, $reply, $limit);
            } catch (NetworkException $e) {
                // Only network errors move the request to the next broker. A cancellation
                // or an error of the request itself goes to the caller at once.
                $errors[(string) $broker->endpoint] = $e;

                // After close() no other broker is tried.
                $this->ensureOpen();
            }
        }

        throw new AllBrokersFailed($errors);
    }

    /**
     * Yields the brokers to try, in order. It is lazy: the list of cold
     * brokers is built only after all wired brokers have failed.
     *
     * @return \Generator<Cluster\Broker>
     */
    private function candidates(): \Generator
    {
        // Prefer brokers that already have a live connection. Reusing
        // a wired broker avoids TCP/TLS/ApiVersions/SASL handshakes.
        // Random pick spreads load when several are wired.
        $wired = array_filter(
            $this->brokers,
            static fn(Cluster\Broker $broker) => $broker->isAlive,
        );

        while ($wired !== []) {
            $key = array_rand($wired);
            yield $wired[$key];
            unset($wired[$key]);
        }

        // Discovered brokers without an open connection. We dial
        // lazily, in random order so that all clients don't dogpile the
        // same broker when the discovered set is freshly populated.
        $cold = array_filter(
            $this->brokers,
            static fn(Cluster\Broker $broker) => !$broker->isAlive,
        );

        while ($cold !== []) {
            $key = array_rand($cold);
            yield $cold[$key];
            unset($cold[$key]);
        }

        // Reached on the first bootstrap (no discovered yet) or when
        // every discovered endpoint is unreachable. The user picked
        // the seed order intentionally, so we don't randomize.
        yield from $this->seeds;
    }

    /**
     * Refreshes the metadata every {@see Config::$metadataMaxAge}, the cached topics too,
     * so new partitions become visible. A failed refresh is tried again at the next interval.
     */
    private function refreshPeriodically(): never
    {
        while (true) {
            delay($this->config->metadataMaxAge);

            try {
                $this->refreshMetadata([...$this->watchedTopics, ...array_keys($this->metadata->topics ?? [])]);
            } catch (Exception $exception) {
                // @infection-ignore-all
                $this->logger->warning('periodic metadata refresh failed', ['exception' => $exception]);
            }
        }
    }

    private function broker(Cluster\NodeId $nodeId, Config\Endpoint $endpoint): Cluster\Broker
    {
        return new Cluster\Broker(
            nodeId: $nodeId,
            endpoint: $endpoint,
            group: $this->group,
            config: $this->config,
            // @infection-ignore-all
            logger: $this->logger->with(['component' => 'connection.factory']),
        );
    }

    /**
     * @param list<string> $topics
     */
    private function createMetadataRequest(array $topics): Generated\MetadataRequest
    {
        /** @var ?UuidInterface $nilUuid */
        static $nilUuid;
        $nilUuid ??= Uuid::fromString(Uuid::NIL);

        return new Generated\MetadataRequest(
            topics: array_map(
                static fn(string $topic) => new Generated\MetadataRequest\MetadataRequestTopic(
                    topicId: $nilUuid,
                    name: $topic,
                ),
                array_values(
                    array_unique(
                        array_merge($this->config->preloadTopics, $topics),
                    ),
                ),
            ),
            allowAutoTopicCreation: false,
            includeClusterAuthorizedOperations: false,
            includeTopicAuthorizedOperations: false,
        );
    }

    /**
     * Returns the error of the topics to look up. An error that cannot be
     * retried comes first, so the lookup stops at once.
     *
     * @param list<string> $topics
     */
    private static function topicError(
        Generated\MetadataResponse $response,
        array $topics,
        bool $allowMissing,
    ): ErrorCode {
        $retriable = ErrorCode::None;

        foreach (Errors::for($response) as $error) {
            if (!$error instanceof Error\TopicError || !\in_array($error->topic, $topics, true)) {
                continue;
            }

            if ($allowMissing && $error->code() === ErrorCode::UnknownTopicOrPartition) {
                continue;
            }

            if (!$error->code()->retriable()) {
                return $error->code();
            }

            $retriable = $error->code();
        }

        return $retriable;
    }

    /**
     * @throws ConnectionClosed
     */
    private function ensureOpen(): void
    {
        if ($this->closed) {
            throw new ConnectionClosed('Cluster is closed.');
        }
    }

    private static function brokerEndpoint(Generated\MetadataResponse\MetadataResponseBroker $broker): Config\Endpoint
    {
        try {
            return Config\Endpoint::fromString("{$broker->host}:{$broker->port}");
        } catch (Exception\InvalidConfiguration $e) {
            throw new Exception\UnexpectedValue("Invalid address for broker {$broker->nodeId}.", previous: $e);
        }
    }

    private function discover(Generated\MetadataResponse $metadata): void
    {
        $next = [];

        foreach ($metadata->brokers as $broker) {
            $next[$broker->nodeId] = self::brokerEndpoint($broker);
        }

        foreach ($this->brokers as $id => $broker) {
            if (!isset($next[$id])) {
                $broker->close();
                unset($this->brokers[$id]);
            }
        }

        foreach ($next as $id => $endpoint) {
            $broker = $this->brokers[$id] ?? null;

            // Same broker, same endpoint. Keep the
            // existing Broker object and its live connections.
            if ($broker?->endpoint->matches($endpoint) === true) {
                continue;
            }

            // Endpoint changed for an existing nodeId, close and replace.
            $broker?->close();

            $this->brokers[$id] = $this->broker(new Cluster\NodeId($id), $endpoint);
        }

        // Always write back what the broker reported, including -1
        // (no controller right now, mid-election). Keeping a stale
        // controllerId here would route controller-only requests to
        // the wrong broker, which would just answer NOT_CONTROLLER.
        $this->controllerId = $metadata->controllerId;
    }

    /**
     * @param positive-int $number the number of the request of this answer
     */
    private function createMetadataSnapshot(Generated\MetadataResponse $metadata, int $number): void
    {
        $brokers = [];

        foreach ($metadata->brokers as $broker) {
            $brokers[$broker->nodeId] = new Metadata\BrokerMetadata(
                id: $broker->nodeId,
                endpoint: self::brokerEndpoint($broker),
                rack: $broker->rack,
            );
        }

        $topics = [];

        foreach ($metadata->topics as $topic) {
            $topicName = $topic->name;
            \assert(\is_string($topicName) && $topicName !== '');

            if ($topic->errorCode !== 0) {
                $error = ErrorCode::tryFrom($topic->errorCode) ?? ErrorCode::UnknownServerError;
                // @infection-ignore-all
                $this->logger->warning('topic metadata error', [
                    'topic' => $topicName,
                    'errorCode' => $topic->errorCode,
                    'error' => $error->name,
                ]);
                // Topic-level error (UNKNOWN_TOPIC_OR_PARTITION, TOPIC_AUTHORIZATION_FAILED): drop from cache.
                $topics[$topicName] = null;
            } else {
                $partitions = [];

                foreach ($topic->partitions as $partition) {
                    if ($partition->leaderId < 0) {
                        // @infection-ignore-all
                        $this->logger->warning('partition has no leader', [
                            'topic' => $topicName,
                            'partition' => $partition->partitionIndex,
                        ]);
                    }

                    $partitions[$partition->partitionIndex] = new Metadata\PartitionMetadata(
                        partition: $partition->partitionIndex,
                        leader: $partition->leaderId,
                        leaderEpoch: $partition->leaderEpoch,
                        replicas: $partition->replicaNodes,
                        isr: $partition->isrNodes,
                    );
                }

                $topics[$topicName] = new Metadata\TopicMetadata(
                    name: $topicName,
                    topicId: $topic->topicId,
                    kind: $topic->isInternal ? Metadata\TopicKind::Internal : Metadata\TopicKind::User,
                    partitions: $partitions,
                );
            }
        }

        // Merge with the existing snapshot: topics that weren't requested
        // in this refresh aren't in $response, so we keep their old entries
        // rather than dropping them. Drop only topic with errorCode !== 0.
        $merged = $this->metadata->topics ?? [];

        foreach ($topics as $name => $topic) {
            // Answers can come in another order than the requests. A late answer
            // must not replace a newer one, for example a good entry with "unknown".
            if (($this->topicAnswers[$name] ?? 0) > $number) {
                continue;
            }

            $this->topicAnswers[$name] = $number;

            if ($topic === null) {
                unset($merged[$name]);
            } else {
                $merged[$name] = $topic;
            }
        }

        $this->metadata = new Metadata(
            brokers: $brokers,
            controllerId: $metadata->controllerId,
            topics: $merged,
            loadedAtMs: (int) (microtime(true) * 1000),
        );
    }
}
