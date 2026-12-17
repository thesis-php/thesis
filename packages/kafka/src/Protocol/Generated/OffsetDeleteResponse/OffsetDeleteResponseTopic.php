<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\OffsetDeleteResponse;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class OffsetDeleteResponseTopic implements Encodable, Decodable
{
    /**
     * @param string $name the topic name
     * @param list<OffsetDeleteResponseTopic\OffsetDeleteResponsePartition> $partitions the responses for each partition
     *     in the topic
     */
    public function __construct(
        public string $name,
        public array $partitions,
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeString($this->name);
        $writer->writeArrayLength(\count($this->partitions));

        foreach ($this->partitions as $item) {
            $item->encode($writer, $version);
        }
    }

    public static function decode(Reader $reader, int $version): static
    {
        $name = $reader->readString();
        $partitionsCount = $reader->readArrayLength();
        $partitions = [];

        for ($i = 0; $i < $partitionsCount; ++$i) {
            $item = OffsetDeleteResponseTopic\OffsetDeleteResponsePartition::decode($reader, $version);
            $partitions[] = $item;
        }

        return new self($name, $partitions);
    }
}
