<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\AlterShareGroupOffsetsRequest;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class AlterShareGroupOffsetsRequestTopic implements Encodable, Decodable
{
    /**
     * @param string $topicName the topic name
     * @param list<AlterShareGroupOffsetsRequestTopic\AlterShareGroupOffsetsRequestPartition> $partitions each partition
     *     to alter offsets for
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public string $topicName,
        public array $partitions,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeCompactString($this->topicName);
        $writer->writeCompactArrayLength(\count($this->partitions));

        foreach ($this->partitions as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $topicName = $reader->readCompactString();
        $partitionsCount = $reader->readCompactArrayLength();
        $partitions = [];

        for ($i = 0; $i < $partitionsCount; ++$i) {
            $item = AlterShareGroupOffsetsRequestTopic\AlterShareGroupOffsetsRequestPartition::decode(
                reader: $reader,
                version: $version,
            );
            $partitions[] = $item;
        }
        $unknownTags = $reader->readTaggedFields();

        return new self($topicName, $partitions, $unknownTags);
    }
}
