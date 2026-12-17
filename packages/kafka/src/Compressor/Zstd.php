<?php

declare(strict_types=1);

namespace Thesis\Kafka\Compressor;

use Thesis\Kafka\Compressor;
use Thesis\Kafka\Exception\MissingExtension;

/**
 * @api
 */
final readonly class Zstd implements Compressor
{
    /**
     * @throws MissingExtension
     */
    public function __construct()
    {
        requiresExtension('zstd');
    }

    public static function supported(): bool
    {
        return \extension_loaded('zstd');
    }

    public function codec(): Codec
    {
        return Codec::Zstd;
    }

    public function compress(string $data): string
    {
        return namespace\compress(zstd_compress(...), $data);
    }

    public function decompress(string $data): string
    {
        return namespace\decompress(zstd_uncompress(...), $data);
    }
}
