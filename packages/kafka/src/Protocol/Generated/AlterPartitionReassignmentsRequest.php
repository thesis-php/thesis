<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<AlterPartitionReassignmentsResponse>
 */
final readonly class AlterPartitionReassignmentsRequest implements Request
{
    public ApiKey $apiKey = ApiKey::AlterPartitionReassignments;

    /**
     * @var class-string<AlterPartitionReassignmentsResponse>
     */
    public string $responseType = AlterPartitionReassignmentsResponse::class;

    /**
     * @param int $timeoutMs the time in ms to wait for the request to complete
     * @param bool $allowReplicationFactorChange the option indicating whether changing the replication factor of any
     *     given partition as part of this request is a valid move
     * @param list<AlterPartitionReassignmentsRequest\ReassignableTopic> $topics the topics to reassign
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $timeoutMs,
        public bool $allowReplicationFactorChange,
        public array $topics,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt32($this->timeoutMs);

        if ($version >= 1) {
            $writer->writeBool($this->allowReplicationFactorChange);
        }
        $writer->writeCompactArrayLength(\count($this->topics));

        foreach ($this->topics as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }
}
