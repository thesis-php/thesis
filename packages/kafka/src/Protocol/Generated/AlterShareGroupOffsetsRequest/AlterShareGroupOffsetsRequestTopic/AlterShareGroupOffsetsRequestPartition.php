<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\AlterShareGroupOffsetsRequest\AlterShareGroupOffsetsRequestTopic;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class AlterShareGroupOffsetsRequestPartition implements Encodable, Decodable
{
    /**
     * @param int $partitionIndex the partition index
     * @param int $startOffset the share-partition start offset
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $partitionIndex,
        public int $startOffset,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt32($this->partitionIndex);
        $writer->writeInt64($this->startOffset);
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $partitionIndex = $reader->readInt32();
        $startOffset = $reader->readInt64();
        $unknownTags = $reader->readTaggedFields();

        return new self($partitionIndex, $startOffset, $unknownTags);
    }
}
