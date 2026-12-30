<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Internal;

use Thesis\Async\Deferred;
use Thesis\Kafka\Exception\ProducerClosed;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Producer;

/**
 * A batch released for sending. The first result wins: an aborted batch is failed by the producer at once,
 * while the task that sends it may still finish later.
 *
 * {@see complete()} and {@see fail()} run in a send, a linger timer or the caller of close(). They only
 * complete the {@see Deferred} of each record: no user code runs there.
 *
 * @internal
 */
final class ReadyBatch
{
    /**
     * True once every record of the batch has a result.
     */
    public private(set) bool $isDone = false;

    /**
     * @var Deferred<null>
     */
    private readonly Deferred $done;

    /**
     * @param non-empty-string $topic
     * @param non-negative-int $partition
     * @param list<Deferred<Producer\Produced>> $records one per appended record, in the order of the batch
     * @param \Closure(): void $onDone called once when every record of the batch has a result
     */
    public function __construct(
        public readonly string $topic,
        public readonly int $partition,
        public readonly Protocol\RecordBatch $batch,
        public readonly array $records,
        private readonly ContextLogger $logger,
        private readonly \Closure $onDone,
    ) {
        $this->done = new Deferred();
    }

    /**
     * Waits until every record of the batch has a result. It never throws the errors of the records.
     */
    public function await(): void
    {
        $this->done->await();
    }

    /**
     * @param ?non-negative-int $offset
     * @param ?non-negative-int $timestamp
     */
    public function complete(?int $offset, ?int $timestamp): void
    {
        if ($this->isDone) {
            return;
        }

        foreach ($this->records as $idx => $result) {
            $result->complete(new Producer\Produced(
                topic: $this->topic,
                partition: $this->partition,
                offset: $offset !== null ? $offset + $idx : null,
                timestamp: $timestamp > 0 ? $timestamp : null,
            ));
        }

        $this->finish();
    }

    /**
     * Fails the records with the error of the send. The sender has logged it.
     */
    public function fail(\Throwable $error): void
    {
        if ($this->isDone) {
            return;
        }

        foreach ($this->records as $result) {
            $result->fail($error);
        }

        $this->finish();
    }

    /**
     * Fails the records with {@see ProducerClosed} and logs it: the producer gave up the batch
     * before it was delivered.
     */
    public function abort(?\Throwable $previous = null): void
    {
        if ($this->isDone) {
            return;
        }

        $error = new ProducerClosed($previous);

        // @infection-ignore-all
        $this->logger->error('produce aborted', [
            'partition' => $this->partition,
            'records' => \count($this->records),
            'exception' => $error,
        ]);

        $this->fail($error);
    }

    private function finish(): void
    {
        $this->isDone = true;
        $this->done->complete(null);
        ($this->onDone)();
    }
}
