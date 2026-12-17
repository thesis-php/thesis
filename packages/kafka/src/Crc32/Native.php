<?php

declare(strict_types=1);

namespace Thesis\Kafka\Crc32;

use Thesis\Kafka\Crc32;

/**
 * @api
 */
final readonly class Native implements Crc32
{
    public function compute(string $data): int
    {
        /** @var array{1: int} */
        $unpacked = unpack('N', hash('crc32c', $data, binary: true));
        $unsigned = $unpacked[1];

        // Kafka stores the checksum as a signed int32.
        return $unsigned > 0x7F_FF_FF_FF ? $unsigned - 0x1_00_00_00_00 : $unsigned;
    }
}
