<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Internal;

use Thesis\Async\Deferred;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Internal\MetadataProvider;
use Thesis\Kafka\Internal\Protocol\Record;
use Thesis\Kafka\Producer;
use function Thesis\Async\onTimer;
use function Thesis\Time\toNs;

/**
 * @internal
 */
final class TopicProducer
{
    /**
     * Open batches, one per partition. Records append() into
     * these. Sealed batches are removed from here and given to the sender.
     *
     * @var array<non-negative-int, OpenBatch>
     */
    private array $open = [];

    /**
     * The cancels of the linger timers, by batch id.
     *
     * @var array<non-empty-string, \Closure(): void>
     */
    private array $timers = [];

    /**
     * The last batch of each partition that a call released by size. It
     * completes when the partition takes the batch. Until then, the calls for
     * this partition wait.
     *
     * @var array<non-negative-int, ?Deferred<null>>
     */
    private array $taken = [];

    /**
     * Released batches that are not delivered yet, by batch id.
     *
     * @var array<non-empty-string, ReadyBatch>
     */
    private array $released = [];

    private TopicProducer\State $state = TopicProducer\State::Ready;

    /**
     * @var non-empty-string
     */
    private string $batchId = 'a';

    /**
     * @param non-empty-string $topic
     */
    public function __construct(
        private readonly string $topic,
        private readonly Producer\TopicPartitioner $partitioner,
        private readonly MetadataProvider $metadata,
        private readonly Sender $sender,
        private readonly Producer\Config $config,
        private readonly ContextLogger $logger,
    ) {}

    /**
     * Appends the record to the batch of its partition. The returned deferred gets the result when the batch
     * is sent and the broker has responded.
     *
     * @return Deferred<Producer\Produced>
     * @throws Exception
     */
    public function queue(Producer\Record $record): Deferred
    {
        $this->ensureReady();

        $topicMetadata = $this->metadata->topic($this->topic);
        $partitions = $topicMetadata->partitions();
        $partition = $record->partition ?? $this->partitioner->partition($record, $partitions);

        while (true) {
            // The producer can close while this call waits.
            $this->ensureReady();

            // A slow partition makes only the callers of this partition wait.
            // A full batch that a call released is in the sender already, also when this wait is cancelled.
            $taken = $this->taken[$partition] ?? null;

            if ($taken !== null && !$taken->isDone) {
                $taken->await();

                continue;
            }

            // Another call can open a batch for this partition while this call waits.
            // So the call always takes the batch that is open now.
            $open = $this->open[$partition] ?? $this->openNew($partition, $partitions);

            if (!$this->batchReady($open, $record)) {
                break;
            }

            if ($this->config->manualFlush) {
                throw new Exception\BatchFull();
            }

            $this->taken[$partition] = $this->release($open, ContextLogger\ReleaseReasonContextKey::Size);
        }

        $open->batch->append($record);
        /** @var Deferred<Producer\Produced> */
        $result = new Deferred();
        $open->records[] = $result;

        if (!$this->config->manualFlush && $open->batch->estimatedSize() >= $this->config->batchSize) {
            // The record is in the batch already, so this call does not wait. The next call does.
            $this->taken[$partition] = $this->release($open, ContextLogger\ReleaseReasonContextKey::Size);
        }

        return $result;
    }

    /**
     * Releases the open batches. Never waits.
     *
     * @return list<ReadyBatch> the batches released so far that are not delivered yet: the caller waits for them.
     *     They never throw the errors of the records.
     */
    public function flush(): array
    {
        foreach ($this->open as $batch) {
            $this->release($batch, ContextLogger\ReleaseReasonContextKey::Manual);
        }

        return array_values($this->released);
    }

    /**
     * Stops new records, wakes the calls that wait for a slow partition, then flushes. Never waits.
     *
     * @return list<ReadyBatch> the batches that are not delivered yet
     */
    public function close(): array
    {
        $this->state = TopicProducer\State::Dead;

        // The woken calls find the producer closed.
        foreach ($this->taken as $taken) {
            if ($taken !== null && !$taken->isDone) {
                $taken->complete(null);
            }
        }

        return $this->flush();
    }

    /**
     * @param non-negative-int $partition
     * @param positive-int $partitions
     */
    private function openNew(int $partition, int $partitions): OpenBatch
    {
        $batch = new Protocol\RecordBatch(
            compressor: $this->config->compressor,
            attributes: new Record\Attributes(
                compression: $this->config->compressor->codec(),
            ),
            crc32c: $this->config->crc32,
        );

        $batchId = $this->batchId;
        $this->batchId = str_increment($this->batchId);

        $open = new OpenBatch(
            id: $batchId,
            topic: $this->topic,
            partition: $partition,
            partitions: $partitions,
            batch: $batch,
        );

        $this->open[$partition] = $open;

        // @infection-ignore-all
        $this->logger->debug('open batch', [
            'partition' => $partition,
            'batchId' => $batchId,
        ]);

        if (!$this->config->manualFlush && toNs($this->config->linger) > 0) {
            /** @var \WeakReference<OpenBatch> */
            $reference = \WeakReference::create($open);

            $this->timers[$batchId] = onTimer(
                $this->config->linger,
                function () use ($reference) {
                    $open = $reference->get();

                    if ($open !== null) {
                        $this->release($open, ContextLogger\ReleaseReasonContextKey::Linger);
                    }
                },
            );
        }

        return $open;
    }

    /**
     * Never waits, so a concurrent call sees the result of the whole release. It also runs in the linger timer,
     * between tasks.
     *
     * @return ?Deferred<null> completes when the partition takes the batch to send it,
     *     or null if no batch was sent
     */
    private function release(OpenBatch $open, ContextLogger\ReleaseReasonContextKey $reason): ?Deferred
    {
        unset($this->open[$open->partition]);

        if ($open->state === OpenBatch\State::Released) {
            return null;
        }

        $cancelTimer = $this->timers[$open->id] ?? null;

        if ($cancelTimer !== null) {
            unset($this->timers[$open->id]);
            $cancelTimer();
        }

        if (\count($open) === 0) {
            // Sealed without any appends. Can happen if linger
            // fires but no records actually accumulated.
            return null;
        }

        // @infection-ignore-all
        $this->logger->debug('release batch', [
            'partition' => $open->partition,
            'batchId' => $open->id,
            'recordCount' => \count($open),
            'estimatedSize' => $open->batch->estimatedSize(),
            'reason' => $reason->name,
        ]);

        // A lookup of the metadata could wait or throw, also in the linger timer.
        // So the partition count is the one that the batch got when it was opened.
        if ($this->partitioner instanceof Producer\StickyTopicPartitioner) {
            $this->partitioner->rotate(
                partition: $open->partition,
                partitions: $open->partitions,
            );
        }

        $id = $open->id;
        $ready = $open->release($this->logger, function () use ($id) {
            unset($this->released[$id]);
        });
        $this->released[$id] = $ready;

        return $this->sender->send($ready);
    }

    /**
     * @throws Exception\ProducerClosed
     */
    private function ensureReady(): void
    {
        if ($this->state === TopicProducer\State::Dead) {
            throw new Exception\ProducerClosed();
        }
    }

    private function batchReady(OpenBatch $open, Producer\Record $record): bool
    {
        if (\count($open) === 0) {
            return false;
        }

        $expectedSize = $open->batch->estimatedSize() + Protocol\RecordBatch::recordOverhead($record);

        return $expectedSize >= $this->config->batchSize;
    }
}
