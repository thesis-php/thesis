<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Internal;

use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Kafka\Exception\ProducerClosed;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Producer;
use Thesis\Kafka\TopicPartition;
use Time\Duration;

/**
 * Gives each released batch to the worker of its (topic, partition). The
 * worker is created on first sight. Each worker sends its own batches, so a
 * slow partition holds back only its own batches. The hand-over never waits.
 *
 * @internal
 */
final readonly class Sender
{
    /**
     * @var TopicPartition\Map<Sender\PartitionWorker>
     */
    private TopicPartition\Map $workers;

    private Sender\BatchProducer $producer;

    /**
     * @param Group $group the group of the client: it runs the sends in flight
     * @param Duration $requestTimeout the time for the network that each Produce attempt gets
     *                                 in addition to {@see Producer\Config::$produceTimeout}
     */
    public function __construct(
        private Group $group,
        Cluster $cluster,
        private Producer\Config $config,
        IdempotencyCoordinator $idempotency,
        Duration $requestTimeout,
        ContextLogger $logger,
    ) {
        $this->workers = new TopicPartition\Map();
        $this->producer = new Sender\BatchProducer(
            cluster: $cluster,
            config: $config,
            idempotency: $idempotency,
            requestTimeout: $requestTimeout,
            // @infection-ignore-all
            logger: $logger->with([
                'component' => 'producer.batchProducer',
            ]),
        );
    }

    /**
     * The batches of one partition are sent in the order of the calls. Never waits.
     *
     * @return Deferred<null> completes when the partition takes the batch to send it
     */
    public function send(ReadyBatch $batch): Deferred
    {
        $tp = new TopicPartition($batch->topic, $batch->partition);

        $worker = ($this->workers[$tp] ??= new Sender\PartitionWorker(
            group: $this->group,
            producer: $this->producer,
            maxInflightProduceRequests: $this->config->maxInflightProduceRequest,
            name: $tp->key(),
        ));

        return $worker->enqueue($batch);
    }

    /**
     * Fails the batches that are not delivered yet with {@see ProducerClosed}
     * and cancels the sends in flight. Never waits.
     */
    public function abort(): void
    {
        foreach ($this->workers->values() as $worker) {
            $worker->abort();
        }
    }

    /**
     * Aborts as {@see abort()} does and waits until the sends in flight have finished.
     */
    public function stop(): void
    {
        // Every partition gives up at once, so the join below waits for no network.
        $this->abort();

        foreach (iterator_to_array($this->workers->values(), preserve_keys: false) as $worker) {
            $worker->stop();
        }
    }
}
