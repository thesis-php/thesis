<?php

declare(strict_types=1);

namespace Thesis\Http\Internal\Http1;

use Thesis\Io\Buffer;
use Thesis\Io\Reader;

/**
 * `readAll()` reads the reader to its end, asking for at most $max bytes at a time.
 *
 * @param positive-int $max
 */
function readAll(Reader $reader, int $max = 65_536): string
{
    $bytes = '';

    while (($chunk = $reader->read($max)) !== null) {
        $bytes .= $chunk;
    }

    return $bytes;
}

/**
 * The status and the message of the MalformedMessage that the call throws, null if the call does not throw it.
 *
 * @param callable(): mixed $call
 */
function rejection(callable $call): ?string
{
    try {
        $call();
    } catch (MalformedMessage $malformed) {
        return "{$malformed->status}: {$malformed->getMessage()}";
    }

    return null;
}

/**
 * A ChunkedReader over the given bytes, with the default limits.
 */
function chunked(string $bytes): ChunkedReader
{
    return new ChunkedReader(new Buffer(), new ScriptedReader($bytes));
}
