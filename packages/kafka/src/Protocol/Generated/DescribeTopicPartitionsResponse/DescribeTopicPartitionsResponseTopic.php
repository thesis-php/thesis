<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\DescribeTopicPartitionsResponse;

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
final readonly class DescribeTopicPartitionsResponseTopic implements Encodable, Decodable
{
    /**
     * @param int $errorCode the topic error, or 0 if there was no error
     * @param ?string $name the topic name
     * @param UuidInterface $topicId the topic id
     * @param bool $isInternal true if the topic is internal
     * @param list<DescribeTopicPartitionsResponseTopic\DescribeTopicPartitionsResponsePartition> $partitions each
     *     partition in the topic
     * @param int $topicAuthorizedOperations 32-bit bitfield to represent authorized operations for this topic
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $errorCode,
        public ?string $name,
        public UuidInterface $topicId,
        public bool $isInternal,
        public array $partitions,
        public int $topicAuthorizedOperations,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt16($this->errorCode);
        $writer->writeCompactNullableString($this->name);
        $writer->writeUuid($this->topicId);
        $writer->writeBool($this->isInternal);
        $writer->writeCompactArrayLength(\count($this->partitions));

        foreach ($this->partitions as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeInt32($this->topicAuthorizedOperations);
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $errorCode = $reader->readInt16();
        $name = $reader->readCompactNullableString();
        $topicId = $reader->readUuid();
        $isInternal = $reader->readBool();
        $partitionsCount = $reader->readCompactArrayLength();
        $partitions = [];

        for ($i = 0; $i < $partitionsCount; ++$i) {
            $item = DescribeTopicPartitionsResponseTopic\DescribeTopicPartitionsResponsePartition::decode(
                reader: $reader,
                version: $version,
            );
            $partitions[] = $item;
        }
        $topicAuthorizedOperations = $reader->readInt32();
        $unknownTags = $reader->readTaggedFields();

        return new self(
            errorCode: $errorCode,
            name: $name,
            topicId: $topicId,
            isInternal: $isInternal,
            partitions: $partitions,
            topicAuthorizedOperations: $topicAuthorizedOperations,
            unknownTags: $unknownTags,
        );
    }
}
