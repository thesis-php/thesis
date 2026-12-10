<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Internal;

use Thesis\Http\BodyReader;
use Thesis\Http\Client\Request;
use Thesis\Http\Headers;
use Thesis\Http\Internal\Http1\Fields;
use Thesis\Http\Internal\Http1\Framing;
use Thesis\Http\Internal\Http1\Version;
use Thesis\Http\Method;
use Uri\Rfc3986\Uri;
use function Thesis\Http\Internal\isToken;
use function Thesis\Http\Internal\quote;

/**
 * An HTTP/1.1 request head contains the request line and header lines. A client writes the head to a
 * connection, and a server parses it. The head carries the request details, HTTP version, body framing
 * and whether the connection stays open.
 *
 * @internal
 */
final readonly class RequestHead
{
    private const int MAX_PORT = 65535;

    public static function of(Request $request, BodyReader $body): self
    {
        if (!isToken($request->method)) {
            throw new \ValueError(\sprintf('A method must be a token, got %s.', quote($request->method)));
        }

        if (\in_array($request->uri->getRawHost(), [null, ''], strict: true)) {
            throw new \ValueError(\sprintf(
                'The URI of a request must have a host, got %s.',
                quote($request->uri->toRawString()),
            ));
        }

        if (!self::hasValidPort($request->uri)) {
            throw new \ValueError(\sprintf(
                'A request port must be at most %d, got %d.',
                self::MAX_PORT,
                $request->uri->getPort(),
            ));
        }

        Fields::assertEndToEnd($request->headers);

        if ($request->headers->has('host')) {
            throw new \ValueError('The header "host" is written by the codec from the URI of a request.');
        }

        $length = $body->size;
        $framing = match (true) {
            $length === null || Fields::hasTrailers($request->headers, $body->mayHaveTrailers) => Framing::Chunked,
            // POST, PUT and PATCH are expected to have content, so an empty body is sent as Content-Length: 0.
            $length > 0,
            \in_array($request->method, [Method::POST, Method::PUT, Method::PATCH], strict: true) => Framing::Length,
            default => Framing::None,
        };

        return new self(
            method: $request->method,
            uri: $request->uri,
            headers: $request->headers,
            framing: $framing,
            length: $framing === Framing::Chunked ? null : $length,
        );
    }

    /**
     * @param non-empty-string $method
     * @param Uri $uri the target with the scheme of the connection and the host from `Host`. An HTTP/1.0 request
     *     without `Host` has only the target. `OPTIONS *` has an empty path, `CONNECT` has only a host and a port
     * @param Headers $headers without the fields that belong to the connection and the fields that `Connection`
     *     names: a proxy must not forward them
     * @param ?non-negative-int $length the number of bytes in the body, null if the body is chunked
     */
    private function __construct(
        public string $method,
        public Uri $uri,
        public Headers $headers,
        public Framing $framing,
        public ?int $length,
    ) {}

    /**
     * The bytes of the head, including the empty line that ends it.
     */
    public function toString(): string
    {
        $bytes = "{$this->method} {$this->target()} HTTP/1.1\r\n";
        $authority = self::authorityOf($this->uri);

        if ($authority !== null) {
            $bytes .= "Host: {$authority}\r\n";
        }

        return $bytes . Fields::format(
            headers: $this->headers,
            version: Version::Http11,
            framing: $this->framing,
            length: $this->length,
            isPersistent: true,
            upgrade: [],
        );
    }

    private static function hasValidPort(Uri $uri): bool
    {
        $port = $uri->getPort();

        return $port === null || $port <= self::MAX_PORT;
    }

    /**
     * The host of a URI, with the port if the URI has one. User info is never included. Null if the URI
     * has no host.
     */
    private static function authorityOf(Uri $uri): ?string
    {
        $host = $uri->getRawHost();
        $port = $uri->getPort();

        return $host === null || $port === null ? $host : "{$host}:{$port}";
    }

    private function target(): string
    {
        $path = $this->uri->getRawPath();
        $query = $this->uri->getRawQuery();

        if ($this->method === Method::OPTIONS && $path === '' && $query === null) {
            return '*';
        }

        if ($path === '') {
            $path = '/';
        }

        return $query === null ? $path : "{$path}?{$query}";
    }
}
