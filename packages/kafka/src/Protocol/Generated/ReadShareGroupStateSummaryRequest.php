<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<ReadShareGroupStateSummaryResponse>
 */
final readonly class ReadShareGroupStateSummaryRequest implements Request
{
    public ApiKey $apiKey = ApiKey::ReadShareGroupStateSummary;

    /**
     * @var class-string<ReadShareGroupStateSummaryResponse>
     */
    public string $responseType = ReadShareGroupStateSummaryResponse::class;

    /**
     * @param string $groupId the group identifier
     * @param list<ReadShareGroupStateSummaryRequest\ReadStateSummaryData> $topics the data for the topics
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public string $groupId,
        public array $topics,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeCompactString($this->groupId);
        $writer->writeCompactArrayLength(\count($this->topics));

        foreach ($this->topics as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }
}
