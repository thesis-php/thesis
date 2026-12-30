<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\FetchSnapshotRequest\TopicSnapshot\PartitionSnapshot;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class SnapshotId implements Encodable, Decodable
{
    /**
     * @param int $endOffset the end offset of the snapshot
     * @param int $epoch the epoch of the snapshot
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $endOffset,
        public int $epoch,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt64($this->endOffset);
        $writer->writeInt32($this->epoch);
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $endOffset = $reader->readInt64();
        $epoch = $reader->readInt32();
        $unknownTags = $reader->readTaggedFields();

        return new self($endOffset, $epoch, $unknownTags);
    }
}
