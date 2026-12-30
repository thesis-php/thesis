<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal;

use Thesis\Kafka\Exception\DecompressedSizeExceeded;

/**
 * Queued after the last readable batch of the partition.
 *
 * @internal
 */
final readonly class PartitionFailure
{
    public function __construct(
        public Cursor $cursor,
        public DecompressedSizeExceeded $error,
    ) {}
}
