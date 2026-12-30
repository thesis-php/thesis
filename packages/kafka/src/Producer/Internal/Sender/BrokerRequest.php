<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Internal\Sender;

use Ramsey\Uuid\UuidInterface;
use Thesis\Async\Once;
use Thesis\Kafka\Exception\UnexpectedValue;
use Thesis\Kafka\Producer\Internal\ReadyBatch;
use Thesis\Kafka\Protocol\Generated\ProduceRequest\TopicProduceData;
use Thesis\Kafka\Protocol\Generated\ProduceRequest\TopicProduceData\PartitionProduceData;
use Thesis\Kafka\Protocol\Generated\ProduceResponse;
use Thesis\Kafka\Protocol\Generated\ProduceResponse\TopicProduceResponse\PartitionProduceResponse;

/**
 * One attempt shared by the partitions of a broker. The first caller sends the request in its own daemon.
 *
 * @internal
 */
final class BrokerRequest
{
    // Leave room for the request header below the broker's default 100 MiB socket.request.max.bytes.
    private const int MAX_BYTES = 99 * 1024 * 1024;

    private int $estimatedLength = 0;

    /**
     * @var array<array-key, array{
     *     name: non-empty-string,
     *     id: UuidInterface,
     *     partitions: array<non-negative-int, PartitionProduceData>
     * }>
     */
    private array $topics = [];

    private bool $isIndexedById = false;

    /**
     * @var Once<?array<string, array<int, PartitionProduceResponse>>>
     */
    private readonly Once $response;

    /**
     * @param callable(self): ?ProduceResponse $send
     * @param-later-invoked-callable $send
     */
    public function __construct(callable $send)
    {
        $this->response = new Once(function () use ($send) {
            $response = $send($this);

            if ($response === null) {
                return null;
            }

            // Produce v13 and later identify topics by UUID. Older versions only send names.
            $this->isIndexedById = array_first($response->responses)?->name === '';

            // Index once. Scanning every partition for each caller would make a large response quadratic.
            $results = [];

            foreach ($response->responses as $topic) {
                $key = $this->isIndexedById ? $topic->topicId->toString() : $topic->name;

                foreach ($topic->partitionResponses as $partition) {
                    $results[$key][$partition->index] = $partition;
                }
            }

            return $results;
        });
    }

    public function accepts(ReadyBatch $batch, UuidInterface $id, string $encoded): bool
    {
        // Pipelined batches of one partition need separate requests, even in the same tick.
        $topic = $this->topics[$batch->topic] ?? null;

        return !isset($topic['partitions'][$batch->partition])
            && ($topic === null || $topic['id']->equals($id))
            && $this->estimatedLength + self::estimateLength($batch, $encoded) <= self::MAX_BYTES;
    }

    /**
     * @throws \Throwable
     */
    public function submit(ReadyBatch $batch, UuidInterface $id, string $encoded): ?PartitionProduceResponse
    {
        $this->estimatedLength += self::estimateLength($batch, $encoded);
        $this->topics[$batch->topic] ??= ['name' => $batch->topic, 'id' => $id, 'partitions' => []];
        $this->topics[$batch->topic]['partitions'][$batch->partition] = new PartitionProduceData(
            index: $batch->partition,
            records: $encoded,
        );

        $results = $this->response->await();

        if ($results === null) {
            return null;
        }

        $key = $this->isIndexedById ? $id->toString() : $batch->topic;

        return $results[$key][$batch->partition]
            ?? throw new UnexpectedValue(
                "Broker omitted partition {$batch->topic}-{$batch->partition} from the Produce response.",
            );
    }

    /**
     * @return list<TopicProduceData>
     */
    public function topics(): array
    {
        $topics = [];

        foreach ($this->topics as $topic) {
            $topics[] = new TopicProduceData($topic['name'], $topic['id'], array_values($topic['partitions']));
        }

        return $topics;
    }

    private static function estimateLength(ReadyBatch $batch, string $encoded): int
    {
        // Count a topic header per partition, allowing for either the name or a UUID and all length fields.
        return \strlen($encoded) + \strlen($batch->topic) + 64;
    }
}
