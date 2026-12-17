<?php

declare(strict_types=1);

namespace Thesis\Kafka;

/**
 * @api
 */
interface Crc32
{
    /**
     * Computes the CRC-32C checksum of the data as Kafka stores it: a signed int32.
     *
     * @param non-empty-string $data
     */
    public function compute(string $data): int;
}
