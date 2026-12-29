<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Internal\Sender;

use Ramsey\Uuid\UuidInterface;
use Thesis\Async\Cancelled;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Exception\NoAvailablePartitionLeader;
use Thesis\Kafka\Exception\ProduceTimedOut;
use Thesis\Kafka\Exception\ProtocolError;
use Thesis\Kafka\Exception\RequestTimedOut;
use Thesis\Kafka\Exception\UnexpectedValue;
use Thesis\Kafka\Exception\UnknownBroker;
use Thesis\Kafka\Exception\UnknownPartition;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Internal\Connection;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\NetworkException;
use Thesis\Kafka\Producer;
use Thesis\Kafka\Producer\Internal\BatchSequence;
use Thesis\Kafka\Producer\Internal\IdempotencyCoordinator;
use Thesis\Kafka\Producer\Internal\ReadyBatch;
use Thesis\Kafka\Protocol\Error\PartitionError;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Protocol\Errors;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\TopicPartition;
use Time\Duration;
use function Thesis\Async\delay;
use function Thesis\Kafka\Internal\backoff;
use function Thesis\Time\toMs;

/**
 * @internal
 */
final readonly class BatchProducer
{
    /**
     * The time limit of one attempt: the broker can use the whole produce timeout, the request timeout
     * is for the network.
     */
    private Duration $attemptTimeout;

    /**
     * @param Duration $requestTimeout the request timeout of the client
     */
    public function __construct(
        private Cluster $cluster,
        private Producer\Config $config,
        private IdempotencyCoordinator $idempotency,
        Duration $requestTimeout,
        private ContextLogger $logger,
    ) {
        $this->attemptTimeout = $config->produceTimeout->add($requestTimeout);
    }

    /**
     * Sends the batch until it is delivered, fails for good or runs out of attempts. Every failure
     * but the cancellation of the calling daemon ends as the result of the batch, never as an exception.
     */
    public function produce(ReadyBatch $batch): void
    {
        $sequence = null;
        $encoded = null;

        for ($attempt = 1;; ++$attempt) {
            try {
                if ($this->config->idempotent) {
                    // Reserve once per batch, even when another partition changes the epoch during a retry.
                    $sequence ??= $this->idempotency->next(
                        tp: new TopicPartition($batch->topic, $batch->partition),
                        count: \count($batch->batch),
                    );
                }

                // The leader and topic id can change on retry. The sequence and compressed bytes stay the same.
                $encoded ??= $batch->batch->encode($sequence);
                $failure = $this->send($batch, $sequence, $encoded, $attempt);

                if ($failure === null) {
                    return;
                }
            } catch (Cancelled $cancelled) {
                // The daemon was cancelled: the batch gets its result from PartitionWorker, and is not sent again.
                throw $cancelled;
            } catch (\Throwable $e) {
                if (!self::retriable($e)) {
                    // @infection-ignore-all
                    $this->logger->error('produce failed permanently', [
                        'topic' => $batch->topic,
                        'partition' => $batch->partition,
                        'attempt' => $attempt,
                        'exception' => $e,
                    ]);

                    $this->failForGood($batch, $sequence, $e);

                    return;
                }

                $failure = $e;
            }

            if ($attempt >= $this->config->produceAttempts) {
                // @infection-ignore-all
                $this->logger->error('produce failed permanently', [
                    'topic' => $batch->topic,
                    'partition' => $batch->partition,
                    'attempt' => $attempt,
                    'exception' => $failure,
                ]);

                $this->failForGood($batch, $sequence, $failure);

                return;
            }

            // @infection-ignore-all
            $this->logger->warning('produce failed, retrying', [
                'topic' => $batch->topic,
                'partition' => $batch->partition,
                'attempt' => $attempt,
                'maxAttempts' => $this->config->produceAttempts,
                'exception' => $failure,
            ]);

            // The leader may change, or may not know a new topic yet.
            // Wait a little and ask for the new leader before the next attempt.
            delay(backoff($attempt));

            try {
                // A silent broker must not hold the batch here either: the refresh has the request timeout.
                $this->cluster->refreshMetadata([$batch->topic]);
            } catch (Exception $e) {
                // The next attempt finds out if the broker is still gone.
                // @infection-ignore-all
                $this->logger->warning('metadata refresh failed', [
                    'topic' => $batch->topic,
                    'partition' => $batch->partition,
                    'attempt' => $attempt,
                    'exception' => $e,
                ]);
            }
        }
    }

    /**
     * Sends the batch once.
     *
     * @param positive-int $attempt
     * @return ?ProtocolError the error of the broker that the next attempt can fix,
     *                        or null when the batch is done
     * @throws \Throwable
     */
    private function send(ReadyBatch $batch, ?BatchSequence $sequence, string $encoded, int $attempt): ?ProtocolError
    {
        [$leaderId, $topicId] = $this->partitionLeader($batch->topic, $batch->partition);

        // @infection-ignore-all
        $this->logger->debug('producing batch', [
            'topic' => $batch->topic,
            'partition' => $batch->partition,
            'recordCount' => \count($batch->records),
            'producerId' => $sequence?->producerId,
            'producerEpoch' => $sequence?->producerEpoch,
            'baseSequence' => $sequence?->baseSequence,
            'attempt' => $attempt,
        ]);

        // A connection that was silent for the whole attempt is closed, so the next attempt uses a new one.
        try {
            $response = $this->cluster->request(
                request: $this->createRequest($batch, $encoded, $topicId),
                timeout: $this->attemptTimeout,
                reply: $this->config->acks === Producer\Acks::None
                    ? Connection\Reply::None
                    : Connection\Reply::Expected,
                brokerId: $leaderId,
            );
        } catch (RequestTimedOut $timedOut) {
            throw new ProduceTimedOut($batch->topic, $batch->partition, $timedOut);
        }

        // No response (Acks::None), no broker-assigned offset/timestamp. We
        // still complete the records so the caller knows the write
        // was at least placed on the wire.
        if ($response === null) {
            $batch->complete(offset: null, timestamp: null);

            return null;
        }

        $partition = self::findPartitionResponse($response, $batch, $topicId);

        $error = ErrorCode::tryFrom($partition->errorCode) ?? ErrorCode::UnknownServerError;

        if ($error === ErrorCode::None) {
            $batch->complete(
                offset: $partition->baseOffset, // @phpstan-ignore argument.type
                timestamp: $partition->logAppendTimeMs, // @phpstan-ignore argument.type
            );

            // @infection-ignore-all
            $this->logger->debug('batch acknowledged', [
                'topic' => $batch->topic,
                'partition' => $batch->partition,
                'baseOffset' => $partition->baseOffset,
            ]);

            return null;
        }

        $failure = new ProtocolError(new Errors([
            new PartitionError(
                topic: $batch->topic,
                partition: $batch->partition,
                code: $error,
                message: $partition->errorMessage,
            ),
        ]));

        if (!$error->retriable()) {
            // @infection-ignore-all
            $this->logger->error('produce failed permanently', [
                'topic' => $batch->topic,
                'partition' => $batch->partition,
                'error' => $error->name,
                'attempt' => $attempt,
            ]);

            $this->failForGood($batch, $sequence, $failure);

            return null;
        }

        return $failure;
    }

    /**
     * The producer does not know whether the broker wrote the batch.
     * So the next batches of the partition start with a new epoch.
     */
    private function failForGood(ReadyBatch $batch, ?BatchSequence $sequence, \Throwable $error): void
    {
        if ($sequence !== null) {
            $this->idempotency->raiseEpoch($sequence);
        }

        $batch->fail($error);
    }

    /**
     * Tells whether a new attempt can fix the failure: the connection was
     * lost, or the metadata is old.
     */
    private static function retriable(\Throwable $e): bool
    {
        return $e instanceof NetworkException
            || $e instanceof UnknownBroker
            || $e instanceof NoAvailablePartitionLeader;
    }

    /**
     * Returns the leader of the partition and the id of the topic.
     * Brokers without topic ids give a nil id.
     *
     * @param non-empty-string $topic
     * @param non-negative-int $partition
     * @return array{non-negative-int, UuidInterface}
     * @throws Exception
     */
    private function partitionLeader(string $topic, int $partition): array
    {
        $topicMetadata = $this->cluster->topic($topic);

        $partitionMetadata = $topicMetadata->partitions[$partition]
            ?? throw new UnknownPartition($topic, $partition);

        if ($partitionMetadata->leader < 0) {
            throw new NoAvailablePartitionLeader($topic, $partition);
        }

        return [$partitionMetadata->leader, $topicMetadata->topicId];
    }

    /**
     * Sets both the name and the id. Produce v13+ sends only the id, older versions only the name.
     */
    private function createRequest(
        ReadyBatch $ready,
        string $encoded,
        UuidInterface $topicId,
    ): Generated\ProduceRequest {
        return new Generated\ProduceRequest(
            transactionalId: null,
            acks: $this->config->acks->value,
            timeoutMs: toMs($this->config->produceTimeout, \RoundingMode::AwayFromZero),
            topicData: [
                new Generated\ProduceRequest\TopicProduceData(
                    name: $ready->topic,
                    topicId: $topicId,
                    partitionData: [
                        new Generated\ProduceRequest\TopicProduceData\PartitionProduceData(
                            index: $ready->partition,
                            records: $encoded,
                        ),
                    ],
                ),
            ],
        );
    }

    private static function findPartitionResponse(
        Generated\ProduceResponse $response,
        ReadyBatch $batch,
        UuidInterface $topicId,
    ): Generated\ProduceResponse\TopicProduceResponse\PartitionProduceResponse {
        foreach ($response->responses as $topic) {
            // Produce v13+ responses have the topic id and an empty name.
            $same = $topic->name === '' ? $topic->topicId->equals($topicId) : $topic->name === $batch->topic;

            if (!$same) {
                continue;
            }

            foreach ($topic->partitionResponses as $partition) {
                if ($partition->index === $batch->partition) {
                    return $partition;
                }
            }
        }

        throw new UnexpectedValue(
            "Broker omitted partition {$batch->topic}-{$batch->partition} from the Produce response.",
        );
    }
}
