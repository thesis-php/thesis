<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer;

use Thesis\Kafka\Compressor;
use Thesis\Kafka\Crc32;
use Time\Duration;
use function Thesis\Time\sec;

/**
 * @api
 */
final readonly class Config
{
    private const int DEFAULT_MIN_BYTES = 1;
    private const int DEFAULT_MAX_BYTES = 50 << 20; // 50 MB
    private const int DEFAULT_MAX_PARTITION_BYTES = 1 << 20; // 1 MB
    private const int DEFAULT_PREFETCH_BUFFER_SIZE = 4;

    public Compressor\Registry $decompressors;

    public Duration $maxWait;

    public Duration $pollTimeout;

    /**
     * @param ?Duration $maxWait how long a broker may hold a fetch that has less than $minBytes, 5 s if null
     * @param ?Duration $pollTimeout how long {@see ConsumeMode::Poll} waits for the first batch, 1 s if null
     * @param positive-int $minBytes
     * @param positive-int $maxBytes
     * @param positive-int $maxPartitionBytes
     * @param non-negative-int $prefetchBufferSize how many batches wait for the reader before the fetch waits
     * @param ?positive-int $maxDecompressedBytes maximum bytes of decoded records per batch, or null for no limit.
     *        LZ4 frames without a content size are checked after decompression.
     */
    public function __construct(
        ?Compressor\Registry $decompressors = null,
        public Crc32 $crc32 = new Crc32\Native(),
        ?Duration $maxWait = null,
        ?Duration $pollTimeout = null,
        public int $minBytes = self::DEFAULT_MIN_BYTES,
        public int $maxBytes = self::DEFAULT_MAX_BYTES,
        public int $maxPartitionBytes = self::DEFAULT_MAX_PARTITION_BYTES,
        public AutoOffsetReset $autoOffsetReset = AutoOffsetReset::Earliest,
        public IsolationLevel $isolationLevel = IsolationLevel::ReadUncommitted,
        public int $prefetchBufferSize = self::DEFAULT_PREFETCH_BUFFER_SIZE,
        public ?GroupConfig $group = null,
        public ?int $maxDecompressedBytes = null,
    ) {
        $this->decompressors = $decompressors ?? Compressor\Registry::available();
        $this->maxWait = $maxWait ?? sec(5);
        $this->pollTimeout = $pollTimeout ?? sec(1);
    }
}
