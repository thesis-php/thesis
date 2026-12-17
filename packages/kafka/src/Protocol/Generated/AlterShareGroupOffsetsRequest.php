<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<AlterShareGroupOffsetsResponse>
 */
final readonly class AlterShareGroupOffsetsRequest implements Request
{
    /**
     * @param string $groupId the group identifier
     * @param list<AlterShareGroupOffsetsRequest\AlterShareGroupOffsetsRequestTopic> $topics the topics to alter offsets
     *     for
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public string $groupId,
        public array $topics,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function apiKey(): ApiKey
    {
        return ApiKey::AlterShareGroupOffsets;
    }

    public function responseType(): string
    {
        return AlterShareGroupOffsetsResponse::class;
    }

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
