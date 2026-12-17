<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\StreamsGroupHeartbeatResponse;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class TaskIds implements Encodable, Decodable
{
    /**
     * @param string $subtopologyId the subtopology identifier
     * @param list<int> $partitions the partitions of the input topics processed by this member
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public string $subtopologyId,
        public array $partitions,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeCompactString($this->subtopologyId);
        $writer->writeCompactArrayLength(\count($this->partitions));

        foreach ($this->partitions as $item) {
            $writer->writeInt32($item);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $subtopologyId = $reader->readCompactString();
        $partitionsCount = $reader->readCompactArrayLength();
        $partitions = [];

        for ($i = 0; $i < $partitionsCount; ++$i) {
            $item = $reader->readInt32();
            $partitions[] = $item;
        }
        $unknownTags = $reader->readTaggedFields();

        return new self($subtopologyId, $partitions, $unknownTags);
    }
}
