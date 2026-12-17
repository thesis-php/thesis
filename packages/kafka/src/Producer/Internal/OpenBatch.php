<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Internal;

use Thesis\Async\Deferred;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Producer;

/**
 * @internal
 */
final class OpenBatch implements \Countable
{
    /**
     * @param non-empty-string $id
     * @param non-empty-string $topic
     * @param non-negative-int $partition
     * @param positive-int $partitions the partition count of the topic when the batch was opened
     * @param list<Deferred<Producer\Produced>> $records one per appended record, in the order of the batch
     */
    public function __construct(
        public readonly string $id,
        public readonly string $topic,
        public readonly int $partition,
        public readonly int $partitions,
        public readonly Protocol\RecordBatch $batch,
        public private(set) OpenBatch\State $state = OpenBatch\State::Accumulate,
        public array $records = [],
    ) {}

    /**
     * @param \Closure(): void $onDone called once when every record of the batch has a result
     */
    public function release(ContextLogger $logger, \Closure $onDone): ReadyBatch
    {
        $this->state = OpenBatch\State::Released;

        return new ReadyBatch(
            topic: $this->topic,
            partition: $this->partition,
            batch: $this->batch,
            records: $this->records,
            logger: $logger,
            onDone: $onDone,
        );
    }

    #[\Override]
    public function count(): int
    {
        return $this->batch->count();
    }
}
