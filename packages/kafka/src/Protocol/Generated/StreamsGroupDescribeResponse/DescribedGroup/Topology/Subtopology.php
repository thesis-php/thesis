<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated\StreamsGroupDescribeResponse\DescribedGroup\Topology;

use Thesis\Kafka\Protocol\Decodable;
use Thesis\Kafka\Protocol\Encodable;
use Thesis\Kafka\Protocol\Generated\StreamsGroupDescribeResponse\TopicInfo;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 */
final readonly class Subtopology implements Encodable, Decodable
{
    /**
     * @param string $subtopologyId string to uniquely identify the subtopology
     * @param list<string> $sourceTopics the topics the subtopology reads from
     * @param list<string> $repartitionSinkTopics the repartition topics the subtopology writes to
     * @param list<TopicInfo> $stateChangelogTopics The set of state changelog topics associated with this subtopology.
     *     Created automatically.
     * @param list<TopicInfo> $repartitionSourceTopics The set of source topics that are internally created repartition
     *     topics. Created automatically.
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public string $subtopologyId,
        public array $sourceTopics,
        public array $repartitionSinkTopics,
        public array $stateChangelogTopics,
        public array $repartitionSourceTopics,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeCompactString($this->subtopologyId);
        $writer->writeCompactArrayLength(\count($this->sourceTopics));

        foreach ($this->sourceTopics as $item) {
            $writer->writeCompactString($item);
        }
        $writer->writeCompactArrayLength(\count($this->repartitionSinkTopics));

        foreach ($this->repartitionSinkTopics as $item) {
            $writer->writeCompactString($item);
        }
        $writer->writeCompactArrayLength(\count($this->stateChangelogTopics));

        foreach ($this->stateChangelogTopics as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeCompactArrayLength(\count($this->repartitionSourceTopics));

        foreach ($this->repartitionSourceTopics as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }

    public static function decode(Reader $reader, int $version): static
    {
        $subtopologyId = $reader->readCompactString();
        $sourceTopicsCount = $reader->readCompactArrayLength();
        $sourceTopics = [];

        for ($i = 0; $i < $sourceTopicsCount; ++$i) {
            $item = $reader->readCompactString();
            $sourceTopics[] = $item;
        }
        $repartitionSinkTopicsCount = $reader->readCompactArrayLength();
        $repartitionSinkTopics = [];

        for ($i = 0; $i < $repartitionSinkTopicsCount; ++$i) {
            $item = $reader->readCompactString();
            $repartitionSinkTopics[] = $item;
        }
        $stateChangelogTopicsCount = $reader->readCompactArrayLength();
        $stateChangelogTopics = [];

        for ($i = 0; $i < $stateChangelogTopicsCount; ++$i) {
            $item = TopicInfo::decode($reader, $version);
            $stateChangelogTopics[] = $item;
        }
        $repartitionSourceTopicsCount = $reader->readCompactArrayLength();
        $repartitionSourceTopics = [];

        for ($i = 0; $i < $repartitionSourceTopicsCount; ++$i) {
            $item = TopicInfo::decode($reader, $version);
            $repartitionSourceTopics[] = $item;
        }
        $unknownTags = $reader->readTaggedFields();

        return new self(
            subtopologyId: $subtopologyId,
            sourceTopics: $sourceTopics,
            repartitionSinkTopics: $repartitionSinkTopics,
            stateChangelogTopics: $stateChangelogTopics,
            repartitionSourceTopics: $repartitionSourceTopics,
            unknownTags: $unknownTags,
        );
    }
}
