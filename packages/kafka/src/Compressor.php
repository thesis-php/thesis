<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Thesis\Kafka\Exception\CompressionFailed;
use Thesis\Kafka\Exception\DecompressedSizeExceeded;

/**
 * @api
 */
interface Compressor
{
    public function codec(): Compressor\Codec;

    /**
     * @param non-empty-string $data
     * @return non-empty-string
     * @throws CompressionFailed
     */
    public function compress(string $data): string;

    /**
     * @param non-empty-string $data
     * @param ?positive-int $maxBytes maximum decoded size in bytes, or null for no limit
     * @return non-empty-string
     * @throws CompressionFailed
     * @throws DecompressedSizeExceeded
     */
    public function decompress(string $data, ?int $maxBytes = null): string;
}
