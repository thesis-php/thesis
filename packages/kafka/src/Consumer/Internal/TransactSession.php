<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal;

use Thesis\Kafka;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Transaction;
use Thesis\Kafka\TransactionalProducer;

/**
 * @internal
 */
final class TransactSession implements Kafka\TransactSession
{
    private bool $isClosed = false;

    private bool $isProcessing = false;

    public function __construct(
        private readonly GroupConsumer $consumer,
        private readonly TransactionalProducer $producer,
    ) {}

    #[\Override]
    public function process(callable $handler): void
    {
        foreach ($this->consumer->consume() as $batch) {
            $this->isProcessing = true;
            $generation = $this->consumer->liveSession();
            $handled = false;

            try {
                $this->producer->transactional(function (Transaction $tx) use ($handler, $batch, &$handled): void {
                    $handler($batch, $tx);
                    $handled = true;
                    $tx->sendOffsets($this->consumer, $batch);
                });
            } catch (\Throwable $error) {
                // A new generation fetches stable committed offsets itself. Never seek its partitions.
                if ($generation !== null && $generation === $this->consumer->liveSession()) {
                    $this->consumer->seek($batch[0]->toTopicPartition(), $batch[0]->offset);
                }

                if ($handled && $error instanceof Exception\AbortableTransaction && (
                    $error->getPrevious() instanceof Exception\CommitRejected
                    || \in_array($error->errorCode, [ErrorCode::RebalanceInProgress, ErrorCode::IllegalGeneration, ErrorCode::UnknownMemberID], true)
                )) {
                    continue;
                }

                throw $error;
            } finally {
                $this->isProcessing = false;

                if ($this->isClosed) {
                    $this->shutdown();
                }
            }
        }
    }

    #[\Override]
    public function close(): void
    {
        $this->isClosed = true;

        // Keep the membership and the producer alive until the current transaction ends.
        if (!$this->isProcessing) {
            $this->shutdown();
        }
    }

    /**
     * @throws Exception
     */
    private function shutdown(): void
    {
        // Stop delivery before closing the producer can suspend.
        try {
            $this->consumer->close();
        } finally {
            $this->producer->close();
        }
    }
}
