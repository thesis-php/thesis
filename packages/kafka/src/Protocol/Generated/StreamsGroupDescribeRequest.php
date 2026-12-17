<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<StreamsGroupDescribeResponse>
 */
final readonly class StreamsGroupDescribeRequest implements Request
{
    /**
     * @param list<string> $groupIds The ids of the groups to describe
     * @param bool $includeAuthorizedOperations whether to include authorized operations
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public array $groupIds,
        public bool $includeAuthorizedOperations,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function apiKey(): ApiKey
    {
        return ApiKey::StreamsGroupDescribe;
    }

    public function responseType(): string
    {
        return StreamsGroupDescribeResponse::class;
    }

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeCompactArrayLength(\count($this->groupIds));

        foreach ($this->groupIds as $item) {
            $writer->writeCompactString($item);
        }
        $writer->writeBool($this->includeAuthorizedOperations);
        $writer->writeTaggedFields($this->unknownTags);
    }
}
