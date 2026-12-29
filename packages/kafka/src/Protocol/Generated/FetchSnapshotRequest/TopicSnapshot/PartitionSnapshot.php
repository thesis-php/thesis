<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\FetchSnapshotRequest\TopicSnapshot;

use Ramsey\Uuid\Uuid;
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
final readonly class PartitionSnapshot implements Encodable, Decodable
{
    /**
     * @param int $partition the partition index
     * @param int $currentLeaderEpoch the current leader epoch of the partition, -1 for unknown leader epoch
     * @param PartitionSnapshot\SnapshotId $snapshotId the snapshot endOffset and epoch to fetch
     * @param int $position the byte position within the snapshot to start fetching from
     * @param UuidInterface $replicaDirectoryId the directory id of the follower fetching
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $partition,
        public int $currentLeaderEpoch,
        public PartitionSnapshot\SnapshotId $snapshotId,
        public int $position,
        public UuidInterface $replicaDirectoryId,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt32($this->partition);
        $writer->writeInt32($this->currentLeaderEpoch);
        $this->snapshotId->encode($writer, $version);
        $writer->writeInt64($this->position);
        $taggedFields = new UnknownTags(iterator_to_array($this->unknownTags));

        if ($version >= 1) {
            if (isset($taggedFields[0])) {
                throw new \UnexpectedValueException('Unknown tag 0 collides with known field ReplicaDirectoryId.');
            }

            if ($this->replicaDirectoryId->toString() !== Uuid::NIL) {
                $tagWriter = new Writer();
                $tagWriter->writeUuid($this->replicaDirectoryId);
                $taggedFields[0] = (string) $tagWriter;
            }
        }
        $writer->writeTaggedFields($taggedFields);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $partition = $reader->readInt32();
        $currentLeaderEpoch = $reader->readInt32();
        $snapshotId = PartitionSnapshot\SnapshotId::decode($reader, $version);
        $position = $reader->readInt64();
        $unknownTags = $reader->readTaggedFields();

        if ($version >= 1) {
            if (isset($unknownTags[0])) {
                $tagReader = new Reader($unknownTags[0]);
                $replicaDirectoryId = $tagReader->readUuid();
                unset($unknownTags[0]);
            } else {
                $replicaDirectoryId = Uuid::fromString(Uuid::NIL);
            }
        } else {
            $replicaDirectoryId = Uuid::fromString(Uuid::NIL);
        }

        return new self($partition, $currentLeaderEpoch, $snapshotId, $position, $replicaDirectoryId, $unknownTags);
    }
}
