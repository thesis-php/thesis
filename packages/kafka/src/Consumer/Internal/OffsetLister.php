<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal;

use Thesis\Kafka\Consumer;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Internal\Retry;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Protocol\Errors;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\TopicPartition;
use Time\Duration;
use function Thesis\Async\all;
use function Thesis\Async\delay;
use function Thesis\Kafka\Internal\backoff;
use function Thesis\Time\toMs;

/**
 * @internal
 */
final readonly class OffsetLister
{
    public function __construct(
        private Cluster $cluster,
        private Consumer\Config $config,
        private Duration $requestTimeout,
        private ContextLogger $logger,
    ) {}

    /**
     * @return ?non-negative-int null if the log has no record at or after the timestamp
     * @throws Exception
     */
    public function offsetForTime(TopicPartition $partition, \DateTimeImmutable $timestamp): ?int
    {
        // Kafka timestamps are whole milliseconds. Rounding down could return an earlier record.
        $seconds = $timestamp->getTimestamp();
        $milliseconds = intdiv($timestamp->getMicrosecond() + 999, 1000);

        if ($seconds < 0 || $seconds > intdiv(PHP_INT_MAX - $milliseconds, 1000)) {
            throw new Exception\InvalidConfiguration('Kafka timestamps must fit in non-negative milliseconds.');
        }

        $timestampMs = $seconds * 1000 + $milliseconds;
        $metadata = $this->cluster->lookup([$partition->topic]);
        $leader = self::leader($metadata, $partition);
        $offsets = $this->listLeader($leader, [$partition], $timestampMs, retryTimeouts: false);
        $offset = $offsets[$partition];

        return $offset < 0 ? null : $offset;
    }

    /**
     * @return non-negative-int
     * @throws Exception
     */
    private static function leader(Cluster\Metadata $metadata, TopicPartition $tp): int
    {
        $topic = $metadata->topics[$tp->topic] ?? throw new Exception\UnknownTopic($tp->topic);
        $leader = $topic->partitions[$tp->partition]->leader
            ?? throw new Exception\UnknownPartition($tp->topic, $tp->partition);

        if ($leader < 0) {
            throw new Exception\NoAvailablePartitionLeader($tp->topic, $tp->partition);
        }

        return $leader;
    }

    /**
     * Asks the leaders at once. Each request has the request timeout of the client.
     *
     * @param non-empty-list<TopicPartition> $partitions
     * @param bool $retryTimeouts true sends a request that runs out of time again, until the caller is cancelled.
     *     false throws {@see Exception\RequestTimedOut}, so the caller can refresh the metadata before a new attempt.
     * @return TopicPartition\Map<non-negative-int>
     * @throws Exception\RequestTimedOut if a request ran out of time and $retryTimeouts is false
     * @throws Exception
     */
    public function list(
        array $partitions,
        Cluster\Metadata $metadata,
        bool $retryTimeouts = true,
    ): TopicPartition\Map {
        $byLeader = [];

        foreach ($partitions as $tp) {
            $byLeader[self::leader($metadata, $tp)][] = $tp;
        }

        $requests = [];

        foreach ($byLeader as $leaderId => $leaderPartitions) {
            $requests[$leaderId] = fn() => $this->listLeader(
                leaderId: $leaderId,
                partitions: $leaderPartitions,
                timestamp: $this->config->autoOffsetReset->value,
                retryTimeouts: $retryTimeouts,
            );
        }

        // The first failure cancels the requests to the other leaders.
        $perLeader = all($requests);

        /** @var TopicPartition\Map<non-negative-int> */
        $result = new TopicPartition\Map();

        foreach ($perLeader as $leaderResult) {
            foreach ($leaderResult as $tp) {
                $offset = $leaderResult[$tp];

                if ($offset < 0) {
                    throw new Exception\UnexpectedValue("ListOffsets returned offset {$offset} for {$tp}.");
                }

                $result[$tp] = $offset;
            }
        }

        return $result;
    }

    /**
     * @param non-negative-int $leaderId
     * @param non-empty-list<TopicPartition> $partitions
     * @return TopicPartition\Map<int<-1, max>>
     * @throws Exception
     */
    private function listLeader(
        int $leaderId,
        array $partitions,
        int $timestamp,
        bool $retryTimeouts,
    ): TopicPartition\Map {
        /** @var array<non-empty-string, list<Generated\ListOffsetsRequest\ListOffsetsTopic\ListOffsetsPartition>> */
        $partitionsByTopic = [];

        foreach ($partitions as $tp) {
            $partitionsByTopic[$tp->topic][] = new Generated\ListOffsetsRequest\ListOffsetsTopic\ListOffsetsPartition(
                partitionIndex: $tp->partition,
                currentLeaderEpoch: -1,
                timestamp: $timestamp,
            );
        }

        $topics = [];

        foreach ($partitionsByTopic as $topic => $listPartitions) {
            $topics[] = new Generated\ListOffsetsRequest\ListOffsetsTopic(
                name: $topic,
                partitions: $listPartitions,
            );
        }

        $request = new Generated\ListOffsetsRequest(
            replicaId: -1, // -1 = consumer, not a replica
            isolationLevel: $this->config->isolationLevel->value,
            topics: $topics,
            timeoutMs: toMs($this->requestTimeout, \RoundingMode::HalfAwayFromZero),
        );

        $response = $this->send($leaderId, $request, $retryTimeouts);

        return self::extract($response, $partitions);
    }

    /**
     * @param non-empty-list<TopicPartition> $partitions
     * @return TopicPartition\Map<int<-1, max>>
     * @throws Exception\ProtocolError
     * @throws Exception\UnexpectedValue
     */
    private static function extract(Generated\ListOffsetsResponse $response, array $partitions): TopicPartition\Map
    {
        $errors = Errors::for($response);

        if (!$errors->isEmpty) {
            throw new Exception\ProtocolError($errors);
        }

        /** @var TopicPartition\Map<int<-1, max>> */
        $result = new TopicPartition\Map();

        foreach ($response->topics as $topicResponse) {
            foreach ($topicResponse->partitions as $partitionResponse) {
                $topic = $topicResponse->name;
                $partition = $partitionResponse->partitionIndex;
                $offset = $partitionResponse->offset;

                if ($topic === '' || $partition < 0 || $offset < -1) {
                    throw new Exception\UnexpectedValue("ListOffsets returned offset {$offset} for {$topic}/{$partition}.");
                }

                $result[new TopicPartition($topic, $partition)] = $offset;
            }
        }

        foreach ($partitions as $tp) {
            if (!isset($result[$tp])) {
                throw new Exception\UnexpectedValue("ListOffsets omitted partition {$tp}.");
            }
        }

        return $result;
    }

    /**
     * Each attempt has its own time limit. A connection that was silent for
     * the whole time is closed, so the next attempt uses a new one.
     *
     * @param non-negative-int $leaderId
     * @throws Exception
     */
    private function send(
        int $leaderId,
        Generated\ListOffsetsRequest $request,
        bool $retryTimeouts,
    ): Generated\ListOffsetsResponse {
        for ($attempt = 1;; ++$attempt) {
            try {
                // The leader from the metadata may not know a new topic yet. It answers
                // with a retriable error, so the request is sent again.
                return $this->cluster->request(
                    request: $request,
                    timeout: $this->requestTimeout,
                    brokerId: $leaderId,
                    retry: new Retry\Operation(
                        static fn(Generated\ListOffsetsResponse $response): ErrorCode => (Errors::for($response)->errors[0] ?? null)?->code() ?? ErrorCode::None,
                        // @infection-ignore-all
                        logger: $this->logger->with([
                            'component' => 'retry',
                            'operation' => 'listOffsets',
                        ]),
                    ),
                );
            } catch (Exception\RequestTimedOut $exception) {
                if (!$retryTimeouts) {
                    throw $exception;
                }

                // @infection-ignore-all
                $this->logger->warning('list offsets timed out, retrying', [
                    'nodeId' => $leaderId,
                    'attempt' => $attempt,
                ]);

                delay(backoff($attempt));
            }
        }
    }
}
