<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal\Cluster\Metadata;

use Ramsey\Uuid\UuidInterface;

/**
 * @internal
 */
final class TopicMetadata
{
    /**
     * @param non-empty-string $name
     * @param array<int, PartitionMetadata> $partitions keyed by partition id
     */
    public function __construct(
        public readonly string $name,
        public readonly UuidInterface $topicId,
        public readonly TopicKind $kind,
        public readonly array $partitions,
    ) {}

    /**
     * @var positive-int
     */
    public int $partitionCount {
        get {
            $count = \count($this->partitions);
            \assert($count > 0);

            return $count;
        }
    }
}
