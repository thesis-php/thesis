<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<ListPartitionReassignmentsResponse>
 */
final readonly class ListPartitionReassignmentsRequest implements Request
{
    public ApiKey $apiKey = ApiKey::ListPartitionReassignments;

    /**
     * @var class-string<ListPartitionReassignmentsResponse>
     */
    public string $responseType = ListPartitionReassignmentsResponse::class;

    /**
     * @param int $timeoutMs the time in ms to wait for the request to complete
     * @param ?list<ListPartitionReassignmentsRequest\ListPartitionReassignmentsTopics> $topics the topics to list
     *     partition reassignments for, or null to list everything
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $timeoutMs,
        public ?array $topics,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt32($this->timeoutMs);

        if ($this->topics === null) {
            $writer->writeCompactNullableArrayLength(null);
        } else {
            $writer->writeCompactNullableArrayLength(\count($this->topics));

            foreach ($this->topics as $item) {
                $item->encode($writer, $version);
            }
        }
        $writer->writeTaggedFields($this->unknownTags);
    }
}
