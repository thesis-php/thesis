<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Internal;

use Thesis\Async\Awaitable;
use Thesis\Async\Cancelled;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Producer;
use Time\Duration;
use function Thesis\Async\shield;

/**
 * Sends records to Kafka, fanning them out to a {@see TopicProducer} per
 * topic (each owns the per-partition batching, partitioning, and linger
 * for its topic) and draining all of them through a single shared
 * {@see Sender}.
 *
 * Topic producers are created lazily on first produce to a topic. The
 * idempotent identity, when enabled, is obtained once and shared across
 * all topics — it belongs to the producer as a whole, not to any one
 * topic.
 *
 * @internal
 */
final class AsyncProducer implements Producer
{
    private readonly IdempotencyCoordinator $idempotencyCoordinator;

    /**
     * @var array<non-empty-string, TopicProducer>
     */
    private array $producers = [];

    /**
     * The single {@see Sender} that every {@see TopicProducer} gives its
     * released batches to. Ordering only needs to hold per (topic, partition),
     * and the sender gives each partition its own worker.
     */
    private readonly Sender $sender;

    /**
     * Null until close() is called. Completes when the producer is closed.
     *
     * @var ?Deferred<null>
     */
    private ?Deferred $closed = null;

    /**
     * @param Group $group the group of the client: it runs the sends of the producer
     * @param Cluster $cluster the connections of the producer, closed by {@see close()}
     * @param Duration $requestTimeout the request timeout of the client
     */
    public function __construct(
        Group $group,
        private readonly Cluster $cluster,
        private readonly Producer\Config $config,
        Duration $requestTimeout,
        private readonly ContextLogger $logger,
    ) {
        $this->idempotencyCoordinator = new IdempotencyCoordinator(
            $cluster,
            // @infection-ignore-all
            $this->logger->with([
                'component' => 'producer.idempotency',
            ]),
        );
        $this->sender = new Sender(
            group: $group,
            cluster: $cluster,
            config: $config,
            idempotency: $this->idempotencyCoordinator,
            requestTimeout: $requestTimeout,
            // @infection-ignore-all
            logger: $this->logger->with([
                'component' => 'producer.sender',
            ]),
        );
    }

    #[\Override]
    public function produce(Producer\Record|array $records): Awaitable|array
    {
        if (!\is_array($records)) {
            return $this->queue($records);
        }

        return $this->queueList($records, logFailures: true);
    }

    #[\Override]
    public function produceSync(Producer\Record|array $records): Producer\Produced|array
    {
        if (!\is_array($records)) {
            return $this->queue($records)->await();
        }

        // The caller gets the failures here, so they are not logged.
        $results = $this->queueList($records, logFailures: false);

        return array_map(static fn(Deferred $result) => $result->await(), $results);
    }

    #[\Override]
    public function flush(): void
    {
        if ($this->closed !== null) {
            return;
        }

        // Every topic releases its batches before the first wait, so no batch waits for the delivery of another.
        $batches = array_map(static fn(TopicProducer $producer) => $producer->flush(), $this->producers);

        foreach (array_merge(...array_values($batches)) as $batch) {
            $batch->await();
        }
    }

    #[\Override]
    public function close(): void
    {
        if ($this->closed !== null) {
            self::awaitClosed($this->closed, $this->sender);

            return;
        }

        // produce() is rejected from now on. The calls that wait for a slow partition wake up and fail.
        /** @var Deferred<null> */
        $closed = new Deferred();
        $this->closed = $closed;

        try {
            $this->deliver();
        } finally {
            try {
                // When the caller is cancelled, the records that are not delivered yet fail with ProducerClosed here.
                shield(function () {
                    $this->sender->stop();
                    $this->cluster->close();
                });
            } finally {
                // The other close() calls wait for this one, also when the cleanup fails.
                $closed->complete(null);
            }
        }
    }

    /**
     * Waits for a close() that another call started. When this caller is cancelled, the records
     * that are not delivered yet fail, so the other call finishes soon.
     *
     * @param Deferred<null> $closed
     */
    private static function awaitClosed(Deferred $closed, Sender $sender): void
    {
        try {
            $closed->await();
        } catch (Cancelled $cancelled) {
            $sender->abort();
            shield($closed->await(...));

            throw $cancelled;
        }
    }

    /**
     * Each TopicProducer releases its open batches. Waits until every batch has a result.
     */
    private function deliver(): void
    {
        // @infection-ignore-all
        $this->logger->info('close producer', [
            'producers' => \count($this->producers),
        ]);

        $batches = array_map(static fn(TopicProducer $producer) => $producer->close(), $this->producers);

        foreach (array_merge(...array_values($batches)) as $batch) {
            $batch->await();
        }
    }

    /**
     * Hands the records over one by one. A record that could not be put into a batch gets a failed result,
     * and the records after it are still handed over.
     *
     * @param non-empty-list<Producer\Record> $records
     * @return non-empty-list<Deferred<Producer\Produced>> in the order of $records
     * @throws Exception\ProducerClosed
     * @throws Cancelled the records queued before are still sent, close() waits for them
     */
    private function queueList(array $records, bool $logFailures): array
    {
        $results = [];

        foreach ($records as $record) {
            try {
                $results[] = $this->queue($record);
            } catch (Cancelled|Exception\ProducerClosed $exception) {
                throw $exception;
            } catch (\Throwable $exception) {
                if ($logFailures) {
                    // @infection-ignore-all
                    $this->logger->error('produce failed', [
                        'topic' => $record->topic ?? $this->config->defaultTopic,
                        'partition' => $record->partition,
                        'exception' => $exception,
                    ]);
                }

                /** @var Deferred<Producer\Produced> */
                $result = new Deferred();
                $result->fail($exception);
                $results[] = $result;
            }
        }

        return $results;
    }

    /**
     * @return Deferred<Producer\Produced>
     * @throws Exception
     * @throws Cancelled if the caller is cancelled while it waits, before the record is in a batch
     */
    private function queue(Producer\Record $record): Deferred
    {
        $this->ensureOpen();

        $topic = $record->topic
            ?? $this->config->defaultTopic
            ?? throw new \LogicException('No producer record topic and no default');

        // @infection-ignore-all
        $logger = $this->logger->with([
            'topic' => $topic,
        ]);

        try {
            if ($this->config->idempotent) {
                $idempotency = $this->idempotencyCoordinator->initialize();
                // @infection-ignore-all
                $logger = $logger->with([
                    'producerId' => $idempotency->producerId,
                ]);

                // The producer can close while it waits for the producer id.
                $this->ensureOpen();
            }

            $producer = $this->producers[$topic] ??= new TopicProducer(
                topic: $topic,
                partitioner: $this->config->partitioner->forTopic($topic),
                metadata: $this->cluster,
                sender: $this->sender,
                config: $this->config,
                logger: $logger,
            );

            return $producer->queue($record);
        } catch (Exception\ProducerClosed $closed) {
            throw $closed;
        } catch (Exception $exception) {
            // close() closes the cluster, which fails the requests this call waited for.
            $this->ensureOpen($exception);

            throw $exception;
        }
    }

    /**
     * @throws Exception\ProducerClosed
     */
    private function ensureOpen(?\Throwable $previous = null): void
    {
        if ($this->closed !== null) {
            throw new Exception\ProducerClosed($previous);
        }
    }
}
