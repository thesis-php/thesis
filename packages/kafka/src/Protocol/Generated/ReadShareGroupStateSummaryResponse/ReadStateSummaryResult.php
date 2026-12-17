<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\ReadShareGroupStateSummaryResponse;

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
final readonly class ReadStateSummaryResult implements Encodable, Decodable
{
    /**
     * @param UuidInterface $topicId the topic identifier
     * @param list<ReadStateSummaryResult\PartitionResult> $partitions the results for the partitions
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public UuidInterface $topicId,
        public array $partitions,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeUuid($this->topicId);
        $writer->writeCompactArrayLength(\count($this->partitions));

        foreach ($this->partitions as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $topicId = $reader->readUuid();
        $partitionsCount = $reader->readCompactArrayLength();
        $partitions = [];

        for ($i = 0; $i < $partitionsCount; ++$i) {
            $item = ReadStateSummaryResult\PartitionResult::decode($reader, $version);
            $partitions[] = $item;
        }
        $unknownTags = $reader->readTaggedFields();

        return new self($topicId, $partitions, $unknownTags);
    }
}
