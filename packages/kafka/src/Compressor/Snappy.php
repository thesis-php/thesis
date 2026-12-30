<?php

declare(strict_types=1);

namespace Thesis\Kafka\Compressor;

use Thesis\Kafka\Compressor;
use Thesis\Kafka\Exception\CompressionFailed;
use Thesis\Kafka\Exception\DecompressedSizeExceeded;
use Thesis\Kafka\Exception\MalformedResponse;
use Thesis\Kafka\Exception\MissingExtension;
use Thesis\Kafka\Protocol\Reader;

/**
 * @api
 */
final readonly class Snappy implements Compressor
{
    /**
     * @throws MissingExtension
     */
    public function __construct()
    {
        requiresExtension('snappy');
    }

    public static function isSupported(): bool
    {
        return \extension_loaded('snappy');
    }

    public function codec(): Codec
    {
        return Codec::Snappy;
    }

    public function compress(string $data): string
    {
        return namespace\compress(snappy_compress(...), $data);
    }

    public function decompress(string $data, ?int $maxBytes = null): string
    {
        try {
            if (!str_starts_with($data, "\x82SNAPPY\0")) {
                return $this->decodeBlock($data, $maxBytes, 0);
            }

            $reader = new Reader($data);
            $reader->read(8);
            $version = $reader->readUint32();
            $compatible = $reader->readUint32();

            if ($version < 1 || $compatible > 1) {
                throw new CompressionFailed('Unsupported xerial Snappy version.');
            }

            $decoded = '';
            do {
                $length = $reader->readUint32();

                if ($length === 0) {
                    throw new CompressionFailed('Empty xerial Snappy block.');
                }

                $decoded .= $this->decodeBlock($reader->read($length), $maxBytes, \strlen($decoded));
            } while ($reader->remaining > 0);

            return $decoded;
        } catch (MalformedResponse $error) {
            throw new CompressionFailed($error->getMessage(), $error);
        }
    }

    /**
     * @param non-empty-string $block
     * @param ?positive-int $maxBytes
     * @return non-empty-string
     */
    private function decodeBlock(string $block, ?int $maxBytes, int $decoded): string
    {
        if ($maxBytes !== null && new Reader($block)->readUnsignedVarint() > $maxBytes - $decoded) {
            throw new DecompressedSizeExceeded($this->codec(), $maxBytes);
        }

        return namespace\decompress(snappy_uncompress(...), $block);
    }
}
