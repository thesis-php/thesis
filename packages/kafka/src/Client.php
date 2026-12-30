<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Thesis\Async\Group;
use Thesis\Async\Service;
use Thesis\Kafka\Consumer\Internal\DirectConsumerFactory;
use Thesis\Kafka\Consumer\Internal\GroupConsumerFactory;
use Thesis\Kafka\Protocol\Generated;
use Time\Duration;
use function Thesis\Time\formatDuration;
use function Thesis\Time\toMs;

/**
 * A client of a Kafka cluster. A passive object until {@see start()}:
 *
 *     $client = new Client(new Config(seeds: ['kafka:9092']));
 *
 *     async(static function (Group $group) use ($client) {
 *         $client->start($group);
 *
 *         try {
 *             $producer = $client->createProducer();
 *             // ...
 *         } finally {
 *             shield(static fn() => timeout(sec(30), $client->stop(...)));
 *         }
 *     });
 *
 * The producers and the consumers of the client run their background work in the group given to {@see start()}:
 * the readers of the connections, the senders, the fetch loops, the heartbeats of a consumer group.
 *
 * @api
 */
final class Client implements Service
{
    private readonly Internal\ContextLogger $logger;

    private ?Group $group = null;

    private ?Internal\Cluster $admin = null;

    private bool $isStopped = false;

    /**
     * The producers and the consumers that {@see stop()} closes.
     *
     * @var \WeakMap<Producer|TransactionalProducer|ConsumerContext, true>
     */
    private \WeakMap $owned;

    /**
     * Does no I/O.
     */
    public function __construct(
        public readonly Config $config,
        LoggerInterface $logger = new NullLogger(),
    ) {
        // @infection-ignore-all
        $this->logger = new Internal\ContextLogger($logger, [
            'component' => 'cluster',
            'clientName' => $config->clientSoftwareName,
            'clientVersion' => $config->clientSoftwareVersion,
        ]);
        $this->owned = new \WeakMap();
    }

    /**
     * Connects to the first seed broker that answers and loads the metadata of the cluster in the calling task,
     * so a wrong address or a failed authentication is known here. A failed start may be tried again.
     *
     * @throws Exception if no seed broker answers or the authentication fails
     * @throws \LogicException if the client has already started
     */
    public function start(Group $group): void
    {
        if ($this->group !== null) {
            throw new \LogicException('The client has already started.');
        }

        $this->group = $group;
        $admin = new Internal\Cluster($group, $this->config, $this->logger);

        try {
            $admin->metadata();
        } catch (\Throwable $exception) {
            $admin->close();
            $this->group = null;

            throw $exception;
        }

        $this->admin = $admin;
    }

    /**
     * Sends a request of the Kafka protocol to a broker that can answer it and returns the response.
     * The errors inside the response are not thrown.
     *
     * @template T of Generated\Response
     * @param Generated\Request<T> $request
     * @param ?Duration $timeout the time limit of the request, {@see Config::$requestTimeout} if null
     * @return T
     * @throws Exception\RequestTimedOut if the time limit ends first
     * @throws Exception
     * @throws \LogicException if the client is not running
     */
    public function request(Generated\Request $request, ?Duration $timeout = null): Generated\Response
    {
        $this->running();

        return $this->admin->request($request, $timeout);
    }

    /**
     * @throws \LogicException if the client is not running
     */
    public function createProducer(Producer\Config $config = new Producer\Config()): Producer
    {
        $group = $this->running();

        $producer = new Producer\Internal\AsyncProducer(
            group: $group,
            cluster: new Internal\Cluster($group, $this->config, $this->logger),
            config: $config,
            requestTimeout: $this->config->requestTimeout,
            // @infection-ignore-all
            logger: $this->logger->with([
                'component' => 'producer',
                'idempotent' => $config->enableIdempotence,
                'compressor' => $config->compressor->codec()->name,
                'inflight' => $config->maxInflightProduceRequest,
                'batchSize' => $config->batchSize,
                'linger' => formatDuration($config->linger),
                'acks' => $config->acks->name,
            ]),
        );
        $this->owned[$producer] = true;

        return $producer;
    }

    /**
     * @throws Exception\InvalidConfiguration
     * @throws \LogicException
     */
    public function createTransactionalProducer(
        string $transactionalId,
        Producer\Config $config = new Producer\Config(),
        ?Duration $transactionTimeout = null,
    ): TransactionalProducer {
        $group = $this->running();
        $ms = $transactionTimeout === null ? 60_000 : toMs($transactionTimeout, \RoundingMode::AwayFromZero);

        if ($transactionalId === '' || $ms < 1 || $ms > 0x7FFFFFFF) {
            throw new Exception\InvalidConfiguration('A transaction needs a non-empty id and a positive int32 timeout in milliseconds.');
        }

        if ($config->acks !== Producer\Acks::All || $config->maxInflightProduceRequest !== 1) {
            throw new Exception\InvalidConfiguration('Transactions require Acks::All and one in-flight request per partition.');
        }

        $logger = $this->logger->with(['component' => 'producer', 'transactionalId' => $transactionalId]);
        $cluster = new Internal\Cluster($group, $this->config, $logger);
        $timeout = $this->config->requestTimeout;
        $manager = new Producer\Internal\TransactionManager($transactionalId, $ms, $cluster, $logger, $timeout);
        $sender = new Producer\Internal\AsyncProducer($group, $cluster, $config, $timeout, $logger, $manager);
        $producer = new Producer\Internal\TransactionalProducer($group, $sender, $manager);
        $this->owned[$producer] = true;

        return $producer;
    }

    /**
     * @param non-empty-string|non-empty-list<non-empty-string> $topics
     * @throws Exception\InvalidConfiguration
     * @throws \LogicException
     */
    public function createTransactSession(
        string|array $topics,
        string $transactionalId,
        Consumer\Config $consumer,
        Producer\Config $producer = new Producer\Config(),
    ): TransactSession {
        $group = $this->running();

        if ($consumer->group === null || $consumer->group->autocommit || $consumer->isolationLevel !== Consumer\IsolationLevel::ReadCommitted) {
            throw new Exception\InvalidConfiguration('A transaction session needs a ReadCommitted group consumer with autocommit off.');
        }

        $writer = $this->createTransactionalProducer($transactionalId, $producer);
        $reader = new GroupConsumerFactory($this->config, $this->logger)->create(
            $group,
            \is_array($topics) ? $topics : [$topics],
            $consumer,
            $consumer->group,
        );
        $this->owned[$reader] = true;

        return new Consumer\Internal\TransactSession($reader, $writer);
    }

    /**
     * Creates a consumer of the topics: a member of a consumer group if the config has a group,
     * otherwise a reader of all partitions.
     *
     * @param non-empty-string|non-empty-list<non-empty-string> $topics
     * @throws Exception\InvalidConfiguration if the config has no group and {@see Consumer\AutoOffsetReset::None}
     * @throws \LogicException if the client is not running
     */
    public function createConsumer(
        string|array $topics,
        Consumer\Config $config = new Consumer\Config(),
    ): Consumer {
        $group = $this->running();

        // Without a group there is no committed offset, so None gives no place to start.
        if ($config->group === null && $config->autoOffsetReset === Consumer\AutoOffsetReset::None) {
            throw new Exception\InvalidConfiguration(
                'A consumer without a group needs AutoOffsetReset::Earliest or AutoOffsetReset::Latest.',
            );
        }

        $topics = \is_array($topics) ? $topics : [$topics];

        $consumer = $config->group === null
            ? new DirectConsumerFactory($this->config, $this->logger)->create($group, $topics, $config)
            : new GroupConsumerFactory($this->config, $this->logger)->create($group, $topics, $config, $config->group);
        $this->owned[$consumer] = true;

        return $consumer;
    }

    /**
     * Reads only the given partitions, without group coordination or commits.
     *
     * @param non-empty-list<Consumer\Partition> $partitions
     * @throws Exception\InvalidConfiguration for a group, a duplicate partition or a missing start with reset disabled
     * @throws \LogicException if the client is not running
     */
    public function createPartitionConsumer(
        array $partitions,
        Consumer\Config $config = new Consumer\Config(),
    ): Consumer {
        $group = $this->running();

        if ($config->group !== null) {
            throw new Exception\InvalidConfiguration('A manual assignment cannot join a consumer group.');
        }

        $topics = [];
        $selection = [];

        foreach ($partitions as $partition) {
            $tp = new TopicPartition($partition->topic, $partition->partition);

            if (isset($selection[$tp->toKey()])) {
                throw new Exception\InvalidConfiguration("Duplicate partition {$tp}.");
            }

            if ($partition->offset === null && $config->autoOffsetReset === Consumer\AutoOffsetReset::None) {
                throw new Exception\InvalidConfiguration("Partition {$tp} needs a starting offset.");
            }

            $topics[$tp->topic] = $tp->topic;
            $selection[$tp->toKey()] = $partition;
        }

        $consumer = new DirectConsumerFactory($this->config, $this->logger)->create(
            group: $group,
            topics: array_values($topics),
            config: $config,
            selection: $selection,
        );
        $this->owned[$consumer] = true;

        return $consumer;
    }

    /**
     * Creates a consumer and gives its record batches to $handler in a background task of the client's group.
     * A batch is a non-empty list of records of one partition, in offset order. The handler also gets
     * a {@see ConsumerSession} to commit with or to stop the subscription.
     *
     * The call returns at once. The loop runs until {@see ConsumerSubscription::close()}, an error
     * or {@see stop()}, also when the handle is not kept. {@see ConsumerSubscription::await()} waits for the loop
     * and throws its error.
     *
     * To read by hand, create a consumer with {@see createConsumer()} and iterate {@see Consumer::consume()}.
     *
     * @param non-empty-string|non-empty-list<non-empty-string> $topics
     * @param callable(non-empty-list<Consumer\Record>, ConsumerSession): void $handler
     * @throws Exception\InvalidConfiguration if the config has no group and {@see Consumer\AutoOffsetReset::None}
     * @throws \LogicException if the client is not running
     */
    public function consume(
        string|array $topics,
        callable $handler,
        Consumer\Config $config = new Consumer\Config(),
    ): ConsumerSubscription {
        $group = $this->running();
        $subscription = new Consumer\Internal\CallableHandler($group, $this->createConsumer($topics, $config));
        $subscription->handle($handler);
        $this->owned[$subscription] = true;

        return $subscription;
    }

    /**
     * Closes the producers and the consumers of the client that are still open, as their `close()` does,
     * then the connections. Bound it with `timeout()` under `shield()`. After it the client cannot start again.
     *
     * @throws \Throwable the first error of a producer or a consumer that failed to close
     */
    public function stop(): void
    {
        if ($this->admin === null) {
            return;
        }

        $this->isStopped = true;
        $failure = null;

        try {
            foreach ($this->owned as $closeable => $_) {
                try {
                    $closeable->close();
                } catch (Exception $exception) {
                    $failure ??= $exception;
                }
            }
        } finally {
            $this->admin->close();
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @phpstan-assert !null $this->admin
     * @throws \LogicException
     */
    private function running(): Group
    {
        if ($this->group === null || $this->admin === null) {
            throw new \LogicException('The client is not running: call start() first.');
        }

        if ($this->isStopped) {
            throw new \LogicException('The client is stopped: create a new one.');
        }

        return $this->group;
    }
}
