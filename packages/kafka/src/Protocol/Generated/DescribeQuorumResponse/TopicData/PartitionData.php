<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\DescribeQuorumResponse\TopicData;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Generated\DescribeQuorumResponse\ReplicaState;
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
     * @param int $errorCode the partition error code
     * @param ?string $errorMessage the error message, or null if there was no error
     * @param int $leaderId the ID of the current leader or -1 if the leader is unknown
     * @param int $leaderEpoch the latest known leader epoch
     * @param int $highWatermark the high water mark
     * @param list<ReplicaState> $currentVoters the current voters of the partition
     * @param list<ReplicaState> $observers the observers of the partition
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $partitionIndex,
        public int $errorCode,
        public ?string $errorMessage,
        public int $leaderId,
        public int $leaderEpoch,
        public int $highWatermark,
        public array $currentVoters,
        public array $observers,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt32($this->partitionIndex);
        $writer->writeInt16($this->errorCode);

        if ($version >= 2) {
            $writer->writeCompactNullableString($this->errorMessage);
        }
        $writer->writeInt32($this->leaderId);
        $writer->writeInt32($this->leaderEpoch);
        $writer->writeInt64($this->highWatermark);
        $writer->writeCompactArrayLength(\count($this->currentVoters));

        foreach ($this->currentVoters as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeCompactArrayLength(\count($this->observers));

        foreach ($this->observers as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $partitionIndex = $reader->readInt32();
        $errorCode = $reader->readInt16();
        $errorMessage = null;

        if ($version >= 2) {
            $errorMessage = $reader->readCompactNullableString();
        }
        $leaderId = $reader->readInt32();
        $leaderEpoch = $reader->readInt32();
        $highWatermark = $reader->readInt64();
        $currentVotersCount = $reader->readCompactArrayLength();
        $currentVoters = [];

        for ($i = 0; $i < $currentVotersCount; ++$i) {
            $item = ReplicaState::decode($reader, $version);
            $currentVoters[] = $item;
        }
        $observersCount = $reader->readCompactArrayLength();
        $observers = [];

        for ($i = 0; $i < $observersCount; ++$i) {
            $item = ReplicaState::decode($reader, $version);
            $observers[] = $item;
        }
        $unknownTags = $reader->readTaggedFields();

        return new self(
            partitionIndex: $partitionIndex,
            errorCode: $errorCode,
            errorMessage: $errorMessage,
            leaderId: $leaderId,
            leaderEpoch: $leaderEpoch,
            highWatermark: $highWatermark,
            currentVoters: $currentVoters,
            observers: $observers,
            unknownTags: $unknownTags,
        );
    }
}
