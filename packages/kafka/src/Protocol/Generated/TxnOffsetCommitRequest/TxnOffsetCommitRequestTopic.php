<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\TxnOffsetCommitRequest;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class TxnOffsetCommitRequestTopic implements Encodable, Decodable
{
    /**
     * @param string $name the topic name
     * @param list<TxnOffsetCommitRequestTopic\TxnOffsetCommitRequestPartition> $partitions the partitions inside the
     *     topic that we want to commit offsets for
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public string $name,
        public array $partitions,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $flexible = $version >= 3;

        if ($flexible) {
            $writer->writeCompactString($this->name);
        } else {
            $writer->writeString($this->name);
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
        $flexible = $version >= 3;

        if ($flexible) {
            $name = $reader->readCompactString();
        } else {
            $name = $reader->readString();
        }

        if ($flexible) {
            $partitionsCount = $reader->readCompactArrayLength();
        } else {
            $partitionsCount = $reader->readArrayLength();
        }
        $partitions = [];

        for ($i = 0; $i < $partitionsCount; ++$i) {
            $item = TxnOffsetCommitRequestTopic\TxnOffsetCommitRequestPartition::decode($reader, $version);
            $partitions[] = $item;
        }

        if ($flexible) {
            $unknownTags = $reader->readTaggedFields();
        } else {
            $unknownTags = new UnknownTags();
        }

        return new self($name, $partitions, $unknownTags);
    }
}
