<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\DescribeTopicPartitionsResponse\DescribeTopicPartitionsResponseTopic;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class DescribeTopicPartitionsResponsePartition implements Encodable, Decodable
{
    /**
     * @param int $errorCode the partition error, or 0 if there was no error
     * @param int $partitionIndex the partition index
     * @param int $leaderId the ID of the leader broker
     * @param int $leaderEpoch the leader epoch of this partition
     * @param list<int> $replicaNodes the set of all nodes that host this partition
     * @param list<int> $isrNodes the set of nodes that are in sync with the leader for this partition
     * @param ?list<int> $eligibleLeaderReplicas the new eligible leader replicas otherwise
     * @param ?list<int> $lastKnownElr the last known ELR
     * @param list<int> $offlineReplicas the set of offline replicas of this partition
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $errorCode,
        public int $partitionIndex,
        public int $leaderId,
        public int $leaderEpoch,
        public array $replicaNodes,
        public array $isrNodes,
        public ?array $eligibleLeaderReplicas,
        public ?array $lastKnownElr,
        public array $offlineReplicas,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt16($this->errorCode);
        $writer->writeInt32($this->partitionIndex);
        $writer->writeInt32($this->leaderId);
        $writer->writeInt32($this->leaderEpoch);
        $writer->writeCompactArrayLength(\count($this->replicaNodes));

        foreach ($this->replicaNodes as $item) {
            $writer->writeInt32($item);
        }
        $writer->writeCompactArrayLength(\count($this->isrNodes));

        foreach ($this->isrNodes as $item) {
            $writer->writeInt32($item);
        }

        if ($this->eligibleLeaderReplicas === null) {
            $writer->writeCompactNullableArrayLength(null);
        } else {
            $writer->writeCompactNullableArrayLength(\count($this->eligibleLeaderReplicas));

            foreach ($this->eligibleLeaderReplicas as $item) {
                $writer->writeInt32($item);
            }
        }

        if ($this->lastKnownElr === null) {
            $writer->writeCompactNullableArrayLength(null);
        } else {
            $writer->writeCompactNullableArrayLength(\count($this->lastKnownElr));

            foreach ($this->lastKnownElr as $item) {
                $writer->writeInt32($item);
            }
        }
        $writer->writeCompactArrayLength(\count($this->offlineReplicas));

        foreach ($this->offlineReplicas as $item) {
            $writer->writeInt32($item);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $errorCode = $reader->readInt16();
        $partitionIndex = $reader->readInt32();
        $leaderId = $reader->readInt32();
        $leaderEpoch = $reader->readInt32();
        $replicaNodesCount = $reader->readCompactArrayLength();
        $replicaNodes = [];

        for ($i = 0; $i < $replicaNodesCount; ++$i) {
            $item = $reader->readInt32();
            $replicaNodes[] = $item;
        }
        $isrNodesCount = $reader->readCompactArrayLength();
        $isrNodes = [];

        for ($i = 0; $i < $isrNodesCount; ++$i) {
            $item = $reader->readInt32();
            $isrNodes[] = $item;
        }
        $eligibleLeaderReplicasCount = $reader->readCompactNullableArrayLength();

        if ($eligibleLeaderReplicasCount === null) {
            $eligibleLeaderReplicas = null;
        } else {
            $eligibleLeaderReplicas = [];

            for ($i = 0; $i < $eligibleLeaderReplicasCount; ++$i) {
                $item = $reader->readInt32();
                $eligibleLeaderReplicas[] = $item;
            }
        }
        $lastKnownElrCount = $reader->readCompactNullableArrayLength();

        if ($lastKnownElrCount === null) {
            $lastKnownElr = null;
        } else {
            $lastKnownElr = [];

            for ($i = 0; $i < $lastKnownElrCount; ++$i) {
                $item = $reader->readInt32();
                $lastKnownElr[] = $item;
            }
        }
        $offlineReplicasCount = $reader->readCompactArrayLength();
        $offlineReplicas = [];

        for ($i = 0; $i < $offlineReplicasCount; ++$i) {
            $item = $reader->readInt32();
            $offlineReplicas[] = $item;
        }
        $unknownTags = $reader->readTaggedFields();

        return new self(
            errorCode: $errorCode,
            partitionIndex: $partitionIndex,
            leaderId: $leaderId,
            leaderEpoch: $leaderEpoch,
            replicaNodes: $replicaNodes,
            isrNodes: $isrNodes,
            eligibleLeaderReplicas: $eligibleLeaderReplicas,
            lastKnownElr: $lastKnownElr,
            offlineReplicas: $offlineReplicas,
            unknownTags: $unknownTags,
        );
    }
}
