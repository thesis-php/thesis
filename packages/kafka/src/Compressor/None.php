<?php

declare(strict_types=1);

namespace Thesis\Kafka\Compressor;

use Thesis\Kafka\Compressor;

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

    public function decompress(string $data): string
    {
        return $data;
    }
}
