<?php

declare(strict_types=1);

namespace Thesis\Http\Internal;

use Thesis\Http\Body\InMemory;
use Thesis\Http\Body\Internal\BufferedBodyReader;
use Thesis\Http\BodyReader;
use Thesis\Http\Internal\Http1\FixedLengthReader;
use Thesis\Io\ConcurrentRead;
use Thesis\Io\IoException;
use const Thesis\Http\DEFAULT_BUFFER_LIMIT;

/**
 * The characters allowed in a token (RFC 9110). A method and a field name are tokens.
 *
 * @internal
 */
const TOKEN_CHARS = '!#$%&\'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

/**
 * The bytes forbidden in a field value: DEL and every control character except the tab.
 *
 * @internal
 */
const FIELD_VALUE_FORBIDDEN_CHARS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F"
    . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

/**
 * @internal
 * @phpstan-assert-if-true =non-empty-string $value
 */
function isToken(string $value): bool
{
    return $value !== '' && strspn($value, TOKEN_CHARS) === \strlen($value);
}

/**
 * @internal
 */
function isFieldValue(string $value): bool
{
    return strcspn($value, FIELD_VALUE_FORBIDDEN_CHARS) === \strlen($value);
}

/**
 * A peer may send a line that is kilobytes long: an error message shows only the start of the line.
 *
 * @internal
 */
const QUOTE_LENGTH = 64;

/**
 * Prepares bytes from a peer or a caller for an error message: control characters are escaped,
 * so they never get into a log unescaped.
 *
 * @internal
 */
function quote(string $bytes): string
{
    if (\strlen($bytes) > QUOTE_LENGTH) {
        $bytes = substr($bytes, 0, QUOTE_LENGTH) . '...';
    }

    return '"' . addcslashes($bytes, "\0..\37\"\\\177..\377") . '"';
}

/**
 * Collects the remaining bytes. The caller owns the reader and closes it after using its trailers.
 *
 * @internal
 * @param non-negative-int $limit
 * @throws ConcurrentRead if another read is pending
 * @throws IoException if reading fails
 * @throws \OverflowException if the remaining payload exceeds the limit
 */
function collectBody(BodyReader $body, int $limit = DEFAULT_BUFFER_LIMIT): string
{
    if ($body instanceof BufferedBodyReader && ($bytes = $body->tryReadBufferedBody($limit)) !== null) {
        return $bytes;
    }

    if ($body instanceof FixedLengthReader && $body->remaining <= $limit && $body->isFullyBuffered) {
        return $body->read(max(1, $body->remaining)) ?? '';
    }

    $chunkSize = $body instanceof InMemory ? max(1, $limit) : 8192;
    $remaining = $limit;
    $bytes = '';

    while (($chunk = $body->read(max(1, min($chunkSize, $remaining)))) !== null) {
        $remaining -= \strlen($chunk);

        if ($remaining < 0) {
            throw new \OverflowException("The body exceeds {$limit} bytes.");
        }

        $bytes .= $chunk;
    }

    return $bytes;
}
