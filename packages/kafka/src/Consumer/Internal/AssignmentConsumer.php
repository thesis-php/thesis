<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal;

use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Thesis\Async\Group;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\TopicPartition;
use Time\Duration;

/**
 * The fetch core shared by every consumer kind (manual, group). Given a concrete set of
 * (topic, partition) → start offset, it spins up one fetch loop per leader ({@see FetchCycle})
 * and decodes the batches. It gives each batch to the owner. An error of the fetch that cannot
 * be fixed goes to the owner too. It does not decide which partitions to read — callers
 * ({@see DirectConsumer}, {@see GroupConsumer}) resolve that and hand it in.
 *
 * {@see AssignmentConsumer::stop()} tears down the current fetch. A subsequent
 * {@see AssignmentConsumer::start()} with a different assignment starts a fresh cycle:
 * this is how a group consumer re-fetches after a rebalance.
 *
 * @internal
 */
final class AssignmentConsumer
{
    private readonly Protocol\RecordBatch $batch;

    private ?FetchCycle $cycle = null;

    /**
     * @param Group $group the group of the client: it runs the fetch loops
     * @param Duration $requestTimeout the request timeout of the client
     */
    public function __construct(
        private readonly Group $group,
        private readonly Cluster $cluster,
        private readonly Consumer\Config $config,
        private readonly OffsetLister $offsets,
        private readonly Duration $requestTimeout,
        private readonly ContextLogger $logger,
    ) {
        $this->batch = new Protocol\RecordBatch(
            decompressors: $config->decompressors,
            crc32c: $config->crc32,
            maxDecompressedBytes: $config->maxDecompressedBytes,
        );
    }

    /**
     * Begin fetching the given partitions. Call {@see stop()} before the next start.
     * Nothing runs when this method throws.
     *
     * @param TopicPartition\Map<non-negative-int> $assignments
     * @param \Closure(non-empty-list<Consumer\Record>): void $deliver gets each batch, it waits while the buffer is full
     * @param \Closure(\Throwable): void $failed gets the error that stopped the fetch, in the task of a fetch loop
     * @throws Exception
     */
    public function start(TopicPartition\Map $assignments, \Closure $deliver, \Closure $failed): void
    {
        \assert($this->cycle === null);

        $subscription = $this->createSubscription($assignments);

        $this->cycle = new FetchCycle(
            group: $this->group,
            cluster: $this->cluster,
            subscription: $subscription,
            offsets: $this->offsets,
            batch: $this->batch,
            config: $this->config,
            requestTimeout: $this->requestTimeout,
            deliver: $deliver,
            failed: $failed,
            logger: $this->logger,
        );

        $this->cycle->start();
    }

    /**
     * Stop the fetch entirely. No batch is delivered after this method returns.
     * After this a new {@see start()} can begin a different assignment.
     * Not for a fetch loop: it would wait for itself.
     */
    public function stop(): void
    {
        // The wait below lets another task call start(). Clear the state first,
        // so this stop() does not touch the new cycle.
        $cycle = $this->cycle;
        $this->cycle = null;

        $cycle?->stop();
    }

    /**
     * @param TopicPartition\Map<non-negative-int> $assignments
     * @throws Exception
     */
    private function createSubscription(TopicPartition\Map $assignments): SubscriptionState
    {
        /** @var ?UuidInterface $topicNilId */
        static $topicNilId = null;
        $topicNilId ??= Uuid::fromString(Uuid::NIL);

        $topics = $assignments->topics();
        \assert(\count($topics) > 0);

        // Resolve which partitions exist and who leads them.
        $metadata = $this->cluster->lookup($topics);

        $subscription = new SubscriptionState($topics);

        foreach ($assignments as $tp) {
            $topic = $tp->topic;
            $partition = $tp->partition;

            $topicMetadata = $metadata->topics[$topic]
                ?? throw new Exception\UnknownTopic($topic);

            if (!$topicMetadata->topicId->equals($topicNilId)) {
                $subscription->mapTopicId($topicMetadata->topicId, $topic);
            }

            /** @var -1|non-negative-int */
            $leader = $topicMetadata->partitions[$partition]->leader ?? -1;

            if ($leader === -1) {
                throw new Exception\NoAvailablePartitionLeader($topic, $partition);
            }

            $subscription->assign($tp, $assignments[$tp], $leader);
        }

        return $subscription;
    }
}
