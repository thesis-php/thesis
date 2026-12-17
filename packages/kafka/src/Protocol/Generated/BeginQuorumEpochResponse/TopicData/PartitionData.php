<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\BeginQuorumEpochResponse\TopicData;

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
     * @param int $errorCode the error code for this partition
     * @param int $leaderId the ID of the current leader or -1 if the leader is unknown
     * @param int $leaderEpoch the latest known leader epoch
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $partitionIndex,
        public int $errorCode,
        public int $leaderId,
        public int $leaderEpoch,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $flexible = $version >= 1;
        $writer->writeInt32($this->partitionIndex);
        $writer->writeInt16($this->errorCode);
        $writer->writeInt32($this->leaderId);
        $writer->writeInt32($this->leaderEpoch);

        if ($flexible) {
            $writer->writeTaggedFields($this->unknownTags);
        }
    }

    public static function decode(Reader $reader, int $version): static
    {
        $flexible = $version >= 1;
        $partitionIndex = $reader->readInt32();
        $errorCode = $reader->readInt16();
        $leaderId = $reader->readInt32();
        $leaderEpoch = $reader->readInt32();

        if ($flexible) {
            $unknownTags = $reader->readTaggedFields();
        } else {
            $unknownTags = new UnknownTags();
        }

        return new self($partitionIndex, $errorCode, $leaderId, $leaderEpoch, $unknownTags);
    }
}
