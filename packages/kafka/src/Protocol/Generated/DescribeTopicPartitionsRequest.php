<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<DescribeTopicPartitionsResponse>
 */
final readonly class DescribeTopicPartitionsRequest implements Request
{
    public ApiKey $apiKey = ApiKey::DescribeTopicPartitions;

    /**
     * @var class-string<DescribeTopicPartitionsResponse>
     */
    public string $responseType = DescribeTopicPartitionsResponse::class;

    /**
     * @param list<DescribeTopicPartitionsRequest\TopicRequest> $topics the topics to fetch details for
     * @param int $responsePartitionLimit the maximum number of partitions included in the response
     * @param ?DescribeTopicPartitionsRequest\Cursor $cursor the first topic and partition index to fetch details for
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public array $topics,
        public int $responsePartitionLimit,
        public ?DescribeTopicPartitionsRequest\Cursor $cursor,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeCompactArrayLength(\count($this->topics));

        foreach ($this->topics as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeInt32($this->responsePartitionLimit);
        $writer->writeInt8($this->cursor === null ? -1 : 1);
        $this->cursor?->encode($writer, $version);
        $writer->writeTaggedFields($this->unknownTags);
    }
}
