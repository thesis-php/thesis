<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Internal;

use Thesis\Http\Headers;
use Thesis\Http\Internal\Http1\Fields;
use Thesis\Http\Internal\Http1\Framing;
use Thesis\Http\Internal\Http1\MalformedMessage;
use Thesis\Http\Internal\Http1\Version;
use Thesis\Http\Method;
use Thesis\Http\Status;
use Thesis\Io\Buffer;
use Thesis\Io\Reader;
use Thesis\Io\ReadFailed;
use Thesis\Io\UnexpectedEof;
use function Thesis\Http\Internal\isFieldValue;
use function Thesis\Http\Internal\quote;

/**
 * An HTTP/1.1 response head contains the status line and header lines. A server writes the head to a
 * connection, and a client parses it. The head carries the response details, HTTP version, body framing
 * and whether the connection stays open.
 *
 * @internal
 */
final readonly class ResponseHead
{
    /**
     * Reads informational responses and the final head under one shared byte limit.
     *
     * @param non-empty-string $method
     * @param positive-int $limit
     */
    public static function read(Buffer $buffer, Reader $reader, string $method, int $limit): self
    {
        $head = null;
        $remaining = $limit;
        do {
            if ($remaining <= 0) {
                throw new MalformedMessage("The response heads exceed {$limit} bytes.");
            }

            try {
                $buffer->fillUntil($reader, "\r\n\r\n", $remaining);
            } catch (UnexpectedEof) {
                if ($head === null && $buffer->count() === 0) {
                    throw new ReadFailed('The peer closed the connection before sending a response.');
                }

                throw new MalformedMessage('The connection ended in a response head.');
            } catch (\OverflowException) {
                throw new MalformedMessage("The response heads exceed {$limit} bytes.");
            }

            $bytes = $buffer->readUntil("\r\n\r\n");
            \assert($bytes !== null);
            $remaining -= \strlen($bytes) + 4;
            $head = self::parse($bytes, $method);
        } while ($head->status < 200 && $head->status !== 101);

        return $head;
    }

    /**
     * An eligible HEAD or 304 response keeps Content-Length in its headers as representation metadata.
     *
     * @param string $bytes the head up to the empty line that ends it, without that line
     * @param non-empty-string $method the method of the request, needed to find the end of the response:
     *     a response to `HEAD` has no body whatever its fields say, and a 2xx response to `CONNECT` starts a tunnel
     * @param positive-int $maxFields
     * @throws MalformedMessage
     */
    public static function parse(string $bytes, string $method, int $maxFields = 100): self
    {
        $lines = explode("\r\n", $bytes);
        $statusLine = array_shift($lines);
        // The reason phrase is optional, and servers omit the space before it as well: "HTTP/1.1 200".
        $parts = explode(' ', $statusLine, limit: 3);
        $version = Version::tryFrom($parts[0]);
        $status = $parts[1] ?? '';

        if (
            $version === null
            || \strlen($status) !== 3
            || strspn($status, '0123456789') !== 3
            || $status[0] === '0'
            || !isFieldValue($parts[2] ?? '')
        ) {
            throw new MalformedMessage(\sprintf(
                'A status line must be HTTP/1.0 or HTTP/1.1, a status of three digits and a reason phrase, got %s.',
                quote($statusLine),
            ));
        }

        /** @var int<100, 999> */
        $status = (int) $status;
        $fields = Fields::parse($lines, $version, $maxFields);
        $headers = $fields->toHeaders();

        if ($fields->contentLength !== null && self::allowsRepresentationLength($method, $status)) {
            $headers = $headers->with('content-length', (string) $fields->contentLength);
        }

        if (($status < 200 || $status === 204) && ($fields->contentLength !== null || $fields->isChunked)) {
            throw new MalformedMessage("Status {$status} forbids response body framing.");
        }

        $framing = match (true) {
            !self::hasBody($method, $status) => Framing::None,
            $fields->isChunked => Framing::Chunked,
            $fields->contentLength !== null => Framing::Length,
            default => Framing::UntilClose,
        };

        return new self(
            status: $status,
            headers: $headers,
            framing: $framing,
            length: match ($framing) {
                Framing::None => 0,
                Framing::Length => $fields->contentLength,
                Framing::Chunked, Framing::UntilClose => null,
            },
            isPersistent: $fields->isPersistent && $framing !== Framing::UntilClose,
        );
    }

    /**
     * @param int<100, 999> $status
     * @param Headers $headers message fields, including the optional Content-Length for an eligible HEAD or 304
     * @param ?non-negative-int $length the number of bytes in the body, null if the body is chunked
     *     or lasts until the connection is closed
     * @param bool $isPersistent whether the connection stays open for the next request
     */
    private function __construct(
        public int $status,
        public Headers $headers,
        public Framing $framing,
        public ?int $length,
        public bool $isPersistent,
    ) {}

    private static function allowsRepresentationLength(string $method, int $status): bool
    {
        return $status === Status::NOT_MODIFIED
            || ($method === Method::HEAD && $status >= 200 && $status !== Status::NO_CONTENT);
    }

    private static function hasBody(string $method, int $status): bool
    {
        return $method !== Method::HEAD
            && $status >= 200
            && $status !== Status::NO_CONTENT
            && $status !== Status::NOT_MODIFIED
            && !($method === Method::CONNECT && $status < 300);
    }
}
