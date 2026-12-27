<?php

declare(strict_types=1);

namespace Thesis\Kafka\Compressor;

use Thesis\Kafka\Compressor;
use Thesis\Kafka\Exception\DecompressedSizeExceeded;

/**
 * @api
 */
enum None implements Compressor
{
    case Compressor;

    public function codec(): Codec
    {
        return Codec::None;
    }

    public function compress(string $data): string
    {
        return $data;
    }

    public function decompress(string $data, ?int $maxBytes = null): string
    {
        if ($maxBytes !== null && \strlen($data) > $maxBytes) {
            throw new DecompressedSizeExceeded($this->codec(), $maxBytes);
        }

        return $data;
    }
}
