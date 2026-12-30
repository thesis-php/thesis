<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\ConsumerGroupDescribeResponse;

use Ramsey\Uuid\UuidInterface;
use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class TopicPartitions implements Encodable, Decodable
{
    /**
     * @param UuidInterface $topicId the topic ID
     * @param string $topicName the topic name
     * @param list<int> $partitions the partitions
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public UuidInterface $topicId,
        public string $topicName,
        public array $partitions,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeUuid($this->topicId);
        $writer->writeCompactString($this->topicName);
        $writer->writeCompactArrayLength(\count($this->partitions));

        foreach ($this->partitions as $item) {
            $writer->writeInt32($item);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $topicId = $reader->readUuid();
        $topicName = $reader->readCompactString();
        $partitionsCount = $reader->readCompactArrayLength();
        $partitions = [];

        for ($i = 0; $i < $partitionsCount; ++$i) {
            $item = $reader->readInt32();
            $partitions[] = $item;
        }
        $unknownTags = $reader->readTaggedFields();

        return new self($topicId, $topicName, $partitions, $unknownTags);
    }
}
