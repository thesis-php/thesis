<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\OffsetCommitResponse;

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
final readonly class OffsetCommitResponseTopic implements Encodable, Decodable
{
    /**
     * @param string $name the topic name
     * @param UuidInterface $topicId the topic ID
     * @param list<OffsetCommitResponseTopic\OffsetCommitResponsePartition> $partitions the responses for each partition
     *     in the topic
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public string $name,
        public UuidInterface $topicId,
        public array $partitions,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $flexible = $version >= 8;

        if ($version <= 9) {
            if ($flexible) {
                $writer->writeCompactString($this->name);
            } else {
                $writer->writeString($this->name);
            }
        }

        if ($version >= 10) {
            $writer->writeUuid($this->topicId);
        }

        if ($flexible) {
            $writer->writeCompactArrayLength(\count($this->partitions));
        } else {
            $writer->writeArrayLength(\count($this->partitions));
        }

        foreach ($this->partitions as $item) {
            $item->encode($writer, $version);
        }

        if ($flexible) {
            $writer->writeTaggedFields($this->unknownTags);
        }
    }

    public static function decode(Reader $reader, int $version): static
    {
        $flexible = $version >= 8;
        $name = '';

        if ($version <= 9) {
            if ($flexible) {
                $name = $reader->readCompactString();
            } else {
                $name = $reader->readString();
            }
        }
        $topicId = Uuid::fromString(Uuid::NIL);

        if ($version >= 10) {
            $topicId = $reader->readUuid();
        }

        if ($flexible) {
            $partitionsCount = $reader->readCompactArrayLength();
        } else {
            $partitionsCount = $reader->readArrayLength();
        }
        $partitions = [];

        for ($i = 0; $i < $partitionsCount; ++$i) {
            $item = OffsetCommitResponseTopic\OffsetCommitResponsePartition::decode($reader, $version);
            $partitions[] = $item;
        }

        if ($flexible) {
            $unknownTags = $reader->readTaggedFields();
        } else {
            $unknownTags = new UnknownTags();
        }

        return new self($name, $topicId, $partitions, $unknownTags);
    }
}
