<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<DescribeQuorumResponse>
 */
final readonly class DescribeQuorumRequest implements Request
{
    /**
     * @param list<DescribeQuorumRequest\TopicData> $topics the topics to describe
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public array $topics,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function apiKey(): ApiKey
    {
        return ApiKey::DescribeQuorum;
    }

    public function responseType(): string
    {
        return DescribeQuorumResponse::class;
    }

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeCompactArrayLength(\count($this->topics));

        foreach ($this->topics as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }
}
