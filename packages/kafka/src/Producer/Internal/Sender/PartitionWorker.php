<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Internal\Sender;

use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\Task;
use Thesis\Async\TaskCancelled;
use Thesis\Kafka\Exception\ProducerClosed;
use Thesis\Kafka\Producer\Internal\ReadyBatch;
use function Thesis\Kafka\Internal\stopDaemon;

/**
 * Sends the batches of one partition in the order of their release, with at most the given number
 * of requests in flight. Each request in flight is a daemon of the client's group.
 *
 * @internal
 */
final class PartitionWorker
{
    /**
     * Batches that wait for a free in-flight slot, each with the deferred that completes when a slot takes it.
     *
     * @var \SplQueue<array{ReadyBatch, Deferred<null>}>
     */
    private readonly \SplQueue $waiting;

    /**
     * The batches in flight and the daemons that send them, by the number of the send.
     *
     * @var array<int, array{ReadyBatch, Task<void>}>
     */
    private array $inflight = [];

    private int $sends = 0;

    private bool $isAborted = false;

    /**
     * @param positive-int $maxInflightProduceRequests
     * @param string $name the topic and the partition, for the names of the daemons
     */
    public function __construct(
        private readonly Group $group,
        private readonly BatchProducer $producer,
        private readonly int $maxInflightProduceRequests,
        private readonly string $name,
    ) {
        $this->waiting = new \SplQueue();
    }

    /**
     * Never waits, so it may be called from a timer callback.
     *
     * @return Deferred<null> completes when an in-flight slot takes the batch
     */
    public function enqueue(ReadyBatch $batch): Deferred
    {
        /** @var Deferred<null> */
        $taken = new Deferred();

        if ($this->isAborted) {
            $batch->abort();
            $taken->complete(null);

            return $taken;
        }

        $this->waiting->enqueue([$batch, $taken]);
        $this->next();

        return $taken;
    }

    /**
     * Fails the batches that are not delivered yet with {@see ProducerClosed} and cancels the sends
     * in flight. A batch that was already written to the socket can still reach the broker. Never waits.
     */
    public function abort(): void
    {
        $this->isAborted = true;

        while (!$this->waiting->isEmpty()) {
            [$batch, $taken] = $this->waiting->dequeue();
            $batch->abort();
            self::markTaken($taken);
        }

        foreach ($this->inflight as [$batch, $send]) {
            $batch->abort();
            $send->cancel();
        }
    }

    /**
     * Aborts the worker and waits until the daemons in flight have finished.
     */
    public function stop(): void
    {
        $this->abort();

        foreach ($this->inflight as [, $send]) {
            stopDaemon($send);
        }
    }

    private function next(): void
    {
        while (
            !$this->isAborted
            && \count($this->inflight) < $this->maxInflightProduceRequests
            && !$this->waiting->isEmpty()
        ) {
            [$batch, $taken] = $this->waiting->dequeue();
            self::markTaken($taken);
            $this->start($batch);
        }
    }

    private function start(ReadyBatch $batch): void
    {
        $id = ++$this->sends;

        try {
            $this->inflight[$id] = [$batch, $this->group->daemon(
                function () use ($batch, $id) {
                    try {
                        $this->producer->produce($batch);
                    } finally {
                        unset($this->inflight[$id]);

                        // A daemon cancelled by its group leaves no record without a result.
                        if (!$batch->isDone) {
                            $batch->abort();
                        }
                    }

                    $this->next();
                },
                label: "kafka produce {$this->name}",
            )];
        } catch (TaskCancelled|\LogicException $exception) {
            // The client's group is finishing, so nothing can send the batch.
            $batch->abort($exception);
        }
    }

    /**
     * A waiting produce() call may have been woken already: close() releases the callers of a closed producer.
     *
     * @param Deferred<null> $taken
     */
    private static function markTaken(Deferred $taken): void
    {
        if (!$taken->isDone) {
            $taken->complete(null);
        }
    }
}
