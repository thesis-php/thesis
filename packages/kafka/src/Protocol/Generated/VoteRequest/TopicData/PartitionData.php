<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\VoteRequest\TopicData;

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
final readonly class PartitionData implements Encodable, Decodable
{
    /**
     * @param int $partitionIndex the partition index
     * @param int $replicaEpoch The epoch of the voter sending the request
     * @param int $replicaId The replica id of the voter sending the request
     * @param UuidInterface $replicaDirectoryId The directory id of the voter sending the request
     * @param UuidInterface $voterDirectoryId The directory id of the voter receiving the request
     * @param int $lastOffsetEpoch the epoch of the last record written to the metadata log
     * @param int $lastOffset the log end offset of the metadata log of the voter sending the request
     * @param bool $preVote whether the request is a PreVote request (not persisted) or not
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $partitionIndex,
        public int $replicaEpoch,
        public int $replicaId,
        public UuidInterface $replicaDirectoryId,
        public UuidInterface $voterDirectoryId,
        public int $lastOffsetEpoch,
        public int $lastOffset,
        public bool $preVote,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt32($this->partitionIndex);
        $writer->writeInt32($this->replicaEpoch);
        $writer->writeInt32($this->replicaId);

        if ($version >= 1) {
            $writer->writeUuid($this->replicaDirectoryId);
        }

        if ($version >= 1) {
            $writer->writeUuid($this->voterDirectoryId);
        }
        $writer->writeInt32($this->lastOffsetEpoch);
        $writer->writeInt64($this->lastOffset);

        if ($version >= 2) {
            $writer->writeBool($this->preVote);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $partitionIndex = $reader->readInt32();
        $replicaEpoch = $reader->readInt32();
        $replicaId = $reader->readInt32();
        $replicaDirectoryId = Uuid::fromString(Uuid::NIL);

        if ($version >= 1) {
            $replicaDirectoryId = $reader->readUuid();
        }
        $voterDirectoryId = Uuid::fromString(Uuid::NIL);

        if ($version >= 1) {
            $voterDirectoryId = $reader->readUuid();
        }
        $lastOffsetEpoch = $reader->readInt32();
        $lastOffset = $reader->readInt64();
        $preVote = false;

        if ($version >= 2) {
            $preVote = $reader->readBool();
        }
        $unknownTags = $reader->readTaggedFields();

        return new self(
            partitionIndex: $partitionIndex,
            replicaEpoch: $replicaEpoch,
            replicaId: $replicaId,
            replicaDirectoryId: $replicaDirectoryId,
            voterDirectoryId: $voterDirectoryId,
            lastOffsetEpoch: $lastOffsetEpoch,
            lastOffset: $lastOffset,
            preVote: $preVote,
            unknownTags: $unknownTags,
        );
    }
}
