<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<DescribeProducersResponse>
 */
final readonly class DescribeProducersRequest implements Request
{
    /**
     * @param list<DescribeProducersRequest\TopicRequest> $topics the topics to list producers for
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public array $topics,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function apiKey(): ApiKey
    {
        return ApiKey::DescribeProducers;
    }

    public function responseType(): string
    {
        return DescribeProducersResponse::class;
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
