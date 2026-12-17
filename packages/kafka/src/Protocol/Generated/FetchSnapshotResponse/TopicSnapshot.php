<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\FetchSnapshotResponse;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class TopicSnapshot implements Encodable, Decodable
{
    /**
     * @param string $name the name of the topic to fetch
     * @param list<TopicSnapshot\PartitionSnapshot> $partitions the partitions to fetch
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public string $name,
        public array $partitions,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeCompactString($this->name);
        $writer->writeCompactArrayLength(\count($this->partitions));

        foreach ($this->partitions as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $name = $reader->readCompactString();
        $partitionsCount = $reader->readCompactArrayLength();
        $partitions = [];

        for ($i = 0; $i < $partitionsCount; ++$i) {
            $item = TopicSnapshot\PartitionSnapshot::decode($reader, $version);
            $partitions[] = $item;
        }
        $unknownTags = $reader->readTaggedFields();

        return new self($name, $partitions, $unknownTags);
    }
}
