<?php

declare(strict_types=1);

namespace Thesis\Kafka\Compressor;

use Thesis\Kafka\Exception\CompressionFailed;
use Thesis\Kafka\Exception\MissingExtension;
use function Thesis\exceptionally;

/**
 * Checks that the PHP extension a compressor needs is loaded.
 *
 * @api
 * @param non-empty-string $extension
 * @throws MissingExtension if the extension is not loaded
 */
function requiresExtension(string $extension): void
{
    if (!\extension_loaded($extension)) {
        throw new MissingExtension($extension);
    }
}

/**
 * Runs the compression function of an extension.
 *
 * @api
 * @param callable(non-empty-string): (false|string) $compressor
 * @param non-empty-string $data
 * @return non-empty-string
 * @throws CompressionFailed if $compressor warns, returns false or returns an empty string
 */
function compress(callable $compressor, string $data): string
{
    try {
        $compressed = exceptionally(static fn() => $compressor($data));
    } catch (\ErrorException $error) {
        throw new CompressionFailed($error->getMessage(), $error);
    }

    if ($compressed === '') {
        throw new CompressionFailed('The compressed output is empty.');
    }

    return $compressed;
}

/**
 * Runs the decompression function of an extension.
 *
 * @api
 * @param callable(non-empty-string): (false|string) $decompressor
 * @param non-empty-string $data
 * @return non-empty-string
 * @throws CompressionFailed if $decompressor warns, returns false or returns an empty string
 */
function decompress(callable $decompressor, string $data): string
{
    try {
        $decompressed = exceptionally(static fn() => $decompressor($data));
    } catch (\ErrorException $error) {
        throw new CompressionFailed($error->getMessage(), $error);
    }

    if ($decompressed === '') {
        throw new CompressionFailed('The decompressed output is empty.');
    }

    return $decompressed;
}
