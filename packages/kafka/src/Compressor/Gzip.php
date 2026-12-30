<?php

declare(strict_types=1);

namespace Thesis\Kafka\Compressor;

use Thesis\Kafka\Compressor;
use Thesis\Kafka\Exception\DecompressedSizeExceeded;
use Thesis\Kafka\Exception\MissingExtension;

/**
 * @api
 */
final readonly class Gzip implements Compressor
{
    /**
     * @throws MissingExtension
     */
    public function __construct(
        private int $level = 6,
    ) {
        requiresExtension('zlib');
    }

    public static function isSupported(): bool
    {
        return \extension_loaded('zlib');
    }

    public function codec(): Codec
    {
        return Codec::Gzip;
    }

    public function compress(string $data): string
    {
        return namespace\compress(fn(string $data) => gzencode($data, $this->level), $data);
    }

    public function decompress(string $data, ?int $maxBytes = null): string
    {
        if ($maxBytes === null) {
            return namespace\decompress(gzdecode(...), $data);
        }

        // gzdecode() reports a size limit and a corrupt stream as the same failure.
        return namespace\decompress(function (string $data) use ($maxBytes) {
            $context = inflate_init(ZLIB_ENCODING_GZIP);

            if ($context === false) {
                return false;
            }

            $decoded = '';

            for ($offset = 0; $offset < \strlen($data); $offset += 1024) {
                $chunk = inflate_add($context, substr($data, $offset, 1024));

                if ($chunk === false) {
                    return false;
                }

                if (\strlen($chunk) > $maxBytes - \strlen($decoded)) {
                    throw new DecompressedSizeExceeded($this->codec(), $maxBytes);
                }

                $decoded .= $chunk;

                if (inflate_get_status($context) === ZLIB_STREAM_END) {
                    return $decoded;
                }
            }

            return false;
        }, $data);
    }
}
