<?php

declare(strict_types=1);

namespace Thesis\Kafka\Exception;

use Thesis\Kafka\Compressor\Codec;
use Thesis\Kafka\Exception;
use Thesis\Kafka\TopicPartition;

/**
 * @api
 */
final class DecompressedSizeExceeded extends Exception
{
    /**
     * @param positive-int $limit
     * @param ?TopicPartition $partition set by the consumer after verifying the batch
     * @param ?non-negative-int $firstOffset
     * @param ?positive-int $nextOffset
     */
    public function __construct(
        public readonly Codec $codec,
        public readonly int $limit,
        public readonly ?TopicPartition $partition = null,
        public readonly ?int $firstOffset = null,
        public readonly ?int $nextOffset = null,
    ) {
        parent::__construct("The {$codec->name} batch exceeds the decompression limit of {$limit} bytes.");
    }
}
