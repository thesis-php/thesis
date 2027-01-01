<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Internal;

use Thesis\Async\Once;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Exception\ProtocolError;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Internal\Retry;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Protocol\Errors;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\TopicPartition;

/**
 * @internal
 */
final class IdempotencyCoordinator
{
    private const int SEQUENCE_MODULUS = 1 << 31;
    private const int MAX_EPOCH = 0x7FFF;

    private ?Idempotency $idempotency = null;

    /**
     * Non-null while an {@see Generated\InitProducerIdRequest} request is in flight, so
     * concurrent first-produce calls share one round-trip.
     *
     * @var ?Once<Idempotency>
     */
    private ?Once $initialize = null;

    /**
     * The numbers of the next batch of each partition.
     *
     * @var TopicPartition\Map<BatchSequence>
     */
    private TopicPartition\Map $sequences;

    public function __construct(
        private readonly Cluster $cluster,
        private readonly ContextLogger $logger,
        public readonly ?TransactionManager $transaction = null,
    ) {
        $this->sequences = new TopicPartition\Map();
    }

    /**
     * Return the producer's idempotent identity, obtaining it from the
     * broker on first call. Subsequent calls send no request;
     * concurrent first calls await a single {@see Generated\InitProducerIdRequest}.
     * The first caller sends it in its own task. When that caller is cancelled,
     * another waiting caller sends it again. After a failed request the next
     * call sends a new one.
     *
     * @throws Exception
     */
    public function initialize(): Idempotency
    {
        if ($this->transaction !== null) {
            return $this->transaction->identity();
        }

        if ($this->idempotency !== null) {
            return $this->idempotency;
        }

        $this->initialize ??= new Once($this->requestIdempotency(...), retryOnCancel: true);

        return $this->initialize->await();
    }

    /**
     * Gives the numbers to the next batch of the partition. Call it only
     * when the partition has no batch in flight. Then the partition can
     * move to the newest epoch and start again at sequence 0.
     *
     * @param non-negative-int $count the number of records in the batch
     * @throws Exception if a new producer id is needed and the request fails
     */
    public function next(TopicPartition $tp, int $count): BatchSequence
    {
        // A batch can already be queued when another batch exhausts the epoch.
        $idempotency = $this->initialize();

        $next = $this->sequences[$tp] ?? null;

        if ($next?->producerId !== $idempotency->producerId || $next->producerEpoch !== $idempotency->producerEpoch) {
            $next = new BatchSequence(
                producerId: $idempotency->producerId,
                producerEpoch: $idempotency->producerEpoch,
                baseSequence: 0,
            );
        }

        $this->sequences[$tp] = new BatchSequence(
            producerId: $next->producerId,
            producerEpoch: $next->producerEpoch,
            baseSequence: ($next->baseSequence + $count) % self::SEQUENCE_MODULUS,
        );

        return $next;
    }

    /**
     * Raises the epoch after a batch failed for good. The broker may have
     * written the batch or not, so the old sequence of the partition is not
     * safe any more. The broker accepts a higher epoch with sequence 0.
     */
    public function raiseEpoch(BatchSequence $failed): void
    {
        $idempotency = $this->idempotency;

        // A failure from another partition may have retired these numbers already.
        if (
            $idempotency?->producerId !== $failed->producerId
            || $idempotency->producerEpoch !== $failed->producerEpoch
        ) {
            return;
        }

        if ($idempotency->producerEpoch === self::MAX_EPOCH) {
            $this->idempotency = null;
            $this->sequences = new TopicPartition\Map();

            return;
        }

        $this->idempotency = new Idempotency(
            producerId: $idempotency->producerId,
            producerEpoch: $idempotency->producerEpoch + 1,
        );

        // @infection-ignore-all
        $this->logger->warning('producer epoch raised', [
            'producerId' => $idempotency->producerId,
            'producerEpoch' => $idempotency->producerEpoch + 1,
        ]);
    }

    /**
     * The body of the request that concurrent callers share.
     *
     * @throws Exception
     */
    private function requestIdempotency(): Idempotency
    {
        try {
            $idempotency = $this->requestProducerId();
        } catch (Exception $exception) {
            // @infection-ignore-all
            $this->logger->critical('failed to obtain producer id', [
                'exception' => $exception,
            ]);

            // The Once keeps its failure for the callers that wait for it. The next call starts a new one.
            $this->initialize = null;

            throw $exception;
        }

        $this->idempotency = $idempotency;
        $this->initialize = null;

        // @infection-ignore-all
        $this->logger->info('producer id obtained', [
            'producerId' => $idempotency->producerId,
            'producerEpoch' => $idempotency->producerEpoch,
        ]);

        return $idempotency;
    }

    /**
     * @throws Exception
     */
    private function requestProducerId(): Idempotency
    {
        $request = new Generated\InitProducerIdRequest(
            transactionalId: null, // null = idempotent, not transactional
            transactionTimeoutMs: 0, // unused without a transactional id
            producerId: -1,
            producerEpoch: -1,
            // KIP-939 2PC — transactional only
            enable2Pc: false,
            keepPreparedTxn: false,
        );

        $response = $this->cluster->request(
            request: $request,
            retry: new Retry\Operation(
                errorOf: static fn(Generated\InitProducerIdResponse $response) => ErrorCode::tryFrom($response->errorCode)
                    ?? ErrorCode::UnknownServerError,
                // @infection-ignore-all
                logger: $this->logger->with([
                    'component' => 'retry',
                    'operation' => 'initProducerId',
                ]),
            ),
        );

        $errors = Errors::for($response);

        if (!$errors->isEmpty) {
            throw new ProtocolError($errors);
        }

        $producerId = $response->producerId;
        \assert($producerId >= 0);

        $producerEpoch = $response->producerEpoch;
        \assert($producerEpoch >= 0);

        return new Idempotency(
            producerId: $producerId,
            producerEpoch: $producerEpoch,
        );
    }
}
