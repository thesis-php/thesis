<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<ElectLeadersResponse>
 */
final readonly class ElectLeadersRequest implements Request
{
    public ApiKey $apiKey = ApiKey::ElectLeaders;

    /**
     * @var class-string<ElectLeadersResponse>
     */
    public string $responseType = ElectLeadersResponse::class;

    /**
     * @param int $electionType Type of elections to conduct for the partition. A value of '0' elects the preferred
     *     replica. A value of '1' elects the first live replica if there are no in-sync replica.
     * @param ?list<ElectLeadersRequest\TopicPartitions> $topicPartitions the topic partitions to elect leaders
     * @param int $timeoutMs the time in ms to wait for the election to complete
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $electionType,
        public ?array $topicPartitions,
        public int $timeoutMs,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $flexible = $version >= 2;

        if ($version >= 1) {
            $writer->writeInt8($this->electionType);
        }

        if ($this->topicPartitions === null) {
            if ($flexible) {
                $writer->writeCompactNullableArrayLength(null);
            } else {
                $writer->writeNullableArrayLength(null);
            }
        } else {
            if ($flexible) {
                $writer->writeCompactNullableArrayLength(\count($this->topicPartitions));
            } else {
                $writer->writeNullableArrayLength(\count($this->topicPartitions));
            }

            foreach ($this->topicPartitions as $item) {
                $item->encode($writer, $version);
            }
        }
        $writer->writeInt32($this->timeoutMs);

        if ($flexible) {
            $writer->writeTaggedFields($this->unknownTags);
        }
    }
}
