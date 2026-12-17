<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<DescribeClusterResponse>
 */
final readonly class DescribeClusterRequest implements Request
{
    /**
     * @param bool $includeClusterAuthorizedOperations whether to include cluster authorized operations
     * @param int $endpointType The endpoint type to describe. 1=brokers, 2=controllers.
     * @param bool $includeFencedBrokers whether to include fenced brokers when listing brokers
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public bool $includeClusterAuthorizedOperations,
        public int $endpointType,
        public bool $includeFencedBrokers,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function apiKey(): ApiKey
    {
        return ApiKey::DescribeCluster;
    }

    public function responseType(): string
    {
        return DescribeClusterResponse::class;
    }

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeBool($this->includeClusterAuthorizedOperations);

        if ($version >= 1) {
            $writer->writeInt8($this->endpointType);
        }

        if ($version >= 2) {
            $writer->writeBool($this->includeFencedBrokers);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }
}
