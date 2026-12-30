<?php

declare(strict_types=1);

namespace Thesis\Kafka\Compressor;

use Thesis\Kafka\Compressor;
use Thesis\Kafka\Exception\CompressionFailed;
use Thesis\Kafka\Exception\DecompressedSizeExceeded;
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

    public static function isSupported(): bool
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

    public function decompress(string $data, ?int $maxBytes = null): string
    {
        if ($maxBytes === null) {
            return namespace\decompress(zstd_uncompress(...), $data);
        }

        if (!\function_exists('zstd_uncompress_init') || !\function_exists('zstd_uncompress_add')) {
            throw new CompressionFailed('A decompression limit requires incremental Zstd support.');
        }

        return namespace\decompress(function (string $data) use ($maxBytes) {
            $context = zstd_uncompress_init();

            if ($context === false) {
                return false;
            }

            $decoded = '';
            $offset = 0;

            foreach (self::blockEnds($data) as $end) {
                $chunk = zstd_uncompress_add($context, substr($data, $offset, $end - $offset));

                if ($chunk === false) {
                    return false;
                }

                if (\strlen($chunk) > $maxBytes - \strlen($decoded)) {
                    throw new DecompressedSizeExceeded($this->codec(), $maxBytes);
                }

                $decoded .= $chunk;
                $offset = $end;
            }

            return $decoded;
        }, $data);
    }

    /**
     * A Zstd block expands to at most 128 KiB. Even a few bytes of input can contain many run-length blocks.
     * The extension does not report whether it reached the end of a frame (RFC 8878, section 3.1.1).
     *
     * @return iterable<int>
     */
    private static function blockEnds(string $data): iterable
    {
        if (\strlen($data) < 5 || !str_starts_with($data, "\x28\xb5\x2f\xfd")) {
            throw new CompressionFailed('Invalid Zstd frame header.');
        }

        $flags = \ord($data[4]);
        $singleSegment = ($flags & 0x20) !== 0;
        $windowBytes = $singleSegment ? 0 : 1;
        $dictionaryBytes = [0, 1, 2, 4][$flags & 3];
        $sizeBytes = [$singleSegment ? 1 : 0, 2, 4, 8][$flags >> 6];
        $offset = 5 + $windowBytes + $dictionaryBytes + $sizeBytes;

        do {
            if ($offset + 3 > \strlen($data)) {
                throw new CompressionFailed('Truncated Zstd block header.');
            }

            $header = \ord($data[$offset]) | (\ord($data[$offset + 1]) << 8) | (\ord($data[$offset + 2]) << 16);
            $last = ($header & 1) !== 0;
            $runLength = (($header >> 1) & 3) === 1;
            $offset += 3 + ($runLength ? 1 : $header >> 3);

            if ($last && ($flags & 4) !== 0) {
                $offset += 4;
            }

            if ($offset > \strlen($data)) {
                throw new CompressionFailed('Truncated Zstd block.');
            }

            yield $offset;
        } while (!$last);
    }
}
