<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer;

use Thesis\Kafka\Client;

/**
 * A manual assignment for {@see Client::createPartitionConsumer()}.
 *
 * @api
 */
final readonly class Partition
{
    /**
     * @param non-empty-string $topic
     * @param non-negative-int $partition
     * @param ?non-negative-int $offset the first offset to read, or null to use autoOffsetReset
     */
    public function __construct(
        public string $topic,
        public int $partition,
        public ?int $offset = null,
    ) {}
}
