<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<DescribeLogDirsResponse>
 */
final readonly class DescribeLogDirsRequest implements Request
{
    /**
     * @param ?list<DescribeLogDirsRequest\DescribableLogDirTopic> $topics each topic that we want to describe log
     *     directories for, or null for all topics
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public ?array $topics,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function apiKey(): ApiKey
    {
        return ApiKey::DescribeLogDirs;
    }

    public function responseType(): string
    {
        return DescribeLogDirsResponse::class;
    }

    public function encode(Writer $writer, int $version): void
    {
        $flexible = $version >= 2;

        if ($this->topics === null) {
            if ($flexible) {
                $writer->writeCompactNullableArrayLength(null);
            } else {
                $writer->writeNullableArrayLength(null);
            }
        } else {
            if ($flexible) {
                $writer->writeCompactNullableArrayLength(\count($this->topics));
            } else {
                $writer->writeNullableArrayLength(\count($this->topics));
            }

            foreach ($this->topics as $item) {
                $item->encode($writer, $version);
            }
        }

        if ($flexible) {
            $writer->writeTaggedFields($this->unknownTags);
        }
    }
}
