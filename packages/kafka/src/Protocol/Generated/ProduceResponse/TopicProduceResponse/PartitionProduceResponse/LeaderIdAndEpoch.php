<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\ProduceResponse\TopicProduceResponse\PartitionProduceResponse;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class LeaderIdAndEpoch implements Encodable, Decodable
{
    /**
     * @param int $leaderId the ID of the current leader or -1 if the leader is unknown
     * @param int $leaderEpoch the latest known leader epoch
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $leaderId,
        public int $leaderEpoch,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $flexible = $version >= 9;
        $writer->writeInt32($this->leaderId);
        $writer->writeInt32($this->leaderEpoch);

        if ($flexible) {
            $writer->writeTaggedFields($this->unknownTags);
        }
    }

    public static function decode(Reader $reader, int $version): static
    {
        $flexible = $version >= 9;
        $leaderId = $reader->readInt32();
        $leaderEpoch = $reader->readInt32();

        if ($flexible) {
            $unknownTags = $reader->readTaggedFields();
        } else {
            $unknownTags = new UnknownTags();
        }

        return new self($leaderId, $leaderEpoch, $unknownTags);
    }
}
