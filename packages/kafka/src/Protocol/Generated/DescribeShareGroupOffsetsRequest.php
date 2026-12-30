<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<DescribeShareGroupOffsetsResponse>
 */
final readonly class DescribeShareGroupOffsetsRequest implements Request
{
    /**
     * @param list<DescribeShareGroupOffsetsRequest\DescribeShareGroupOffsetsRequestGroup> $groups the groups to
     *     describe offsets for
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public array $groups,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function apiKey(): ApiKey
    {
        return ApiKey::DescribeShareGroupOffsets;
    }

    public function responseType(): string
    {
        return DescribeShareGroupOffsetsResponse::class;
    }

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeCompactArrayLength(\count($this->groups));

        foreach ($this->groups as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }
}
