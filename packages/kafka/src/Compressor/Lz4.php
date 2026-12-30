<?php

declare(strict_types=1);

namespace Thesis\Kafka\Compressor;

use Thesis\Kafka\Compressor;
use Thesis\Kafka\Exception\DecompressedSizeExceeded;
use Thesis\Kafka\Exception\MissingExtension;

/**
 * @api
 */
final readonly class Lz4 implements Compressor
{
    /**
     * @throws MissingExtension
     */
    public function __construct()
    {
        if (!self::isSupported()) {
            throw new MissingExtension('lz4');
        }
    }

    public static function isSupported(): bool
    {
        return \function_exists('lz4_compress_frame') && \function_exists('lz4_uncompress_frame');
    }

    public function codec(): Codec
    {
        return Codec::Lz4;
    }

    public function compress(string $data): string
    {
        return namespace\compress(lz4_compress_frame(...), $data);
    }

    public function decompress(string $data, ?int $maxBytes = null): string
    {
        // FLG bit 3 announces an unsigned little-endian size after the magic, FLG and BD.
        if ($maxBytes !== null && \strlen($data) >= 14 && (\ord($data[4]) & 0x08) !== 0) {
            /** @var array{1: int} */
            $size = unpack('P', $data, 6);

            if ($size[1] < 0 || $size[1] > $maxBytes) {
                throw new DecompressedSizeExceeded($this->codec(), $maxBytes);
            }
        }

        $decoded = namespace\decompress(lz4_uncompress_frame(...), $data);

        if ($maxBytes !== null && \strlen($decoded) > $maxBytes) {
            throw new DecompressedSizeExceeded($this->codec(), $maxBytes);
        }

        return $decoded;
    }
}
