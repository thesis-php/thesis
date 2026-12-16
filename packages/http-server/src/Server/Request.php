<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Thesis\Http\BodyReader;
use Thesis\Http\Cookies;
use Thesis\Http\Headers;
use Thesis\Net\Address;
use Thesis\Net\InetAddress;
use Thesis\Net\TlsInfo;
use Uri\InvalidUriException;
use Uri\Rfc3986\Uri;
use const Thesis\Http\EMPTY_BODY;
use const Thesis\Http\EMPTY_HEADERS;

/**
 * Incoming HTTP request.
 *
 * @api
 * @phpstan-type QueryParams array<array-key, string|QueryParams>
 * @phpstan-import-type HeadersInput from Headers
 */
final class Request
{
    /**
     * @var non-empty-string
     * @phpstan-ignore property.uninitialized (A generator initializes the ID on first read.)
     */
    public private(set) string $id {
        get => $this->id ??= $this->requestIdGenerator->next($this->headers);
    }

    /**
     * @phpstan-ignore property.uninitializedReadonly (A supplied ID needs no generator.)
     */
    private readonly RequestIdGenerator $requestIdGenerator;

    public readonly ?string $clientIp;

    public readonly Headers $headers;

    /**
     * @phpstan-ignore property.uninitialized (An empty body gets its own handoff on first access.)
     */
    public private(set) RequestBody $body {
        get => $this->body ??= new RequestBody(EMPTY_BODY, $this->headers);
    }

    public readonly Uri $uri;

    private ?Cookies $parsedCookies = null;

    public Cookies $cookies {
        get => $this->parsedCookies ??= new Cookies($this->headers);
    }

    /**
     * @var QueryParams|null
     */
    private ?array $parsedQuery = null;

    /**
     * @var QueryParams
     */
    public array $query {
        get {
            if ($this->parsedQuery === null) {
                parse_str($this->uri->getRawQuery() ?? '', $parameters);
                /** @var QueryParams $parameters */
                $this->parsedQuery = $parameters;
            }

            return $this->parsedQuery;
        }
    }

    /**
     * @param non-empty-string $method
     * @param HeadersInput $headers
     * @param non-empty-string|RequestIdGenerator $id a ready ID or the generator called on first read
     * @throws InvalidUriException if the URI string is invalid
     * @throws \ValueError if a header name or value is invalid
     */
    public function __construct(
        public readonly string $method,
        string|Uri $uri,
        array|Headers $headers = EMPTY_HEADERS,
        string|BodyReader $body = EMPTY_BODY,
        public readonly ?Address $localAddress = null,
        public readonly ?Address $remoteAddress = null,
        public readonly ?TlsInfo $tls = null,
        ?string $clientIp = null,
        string|RequestIdGenerator $id = new RequestIdGenerator\FromHeader(),
    ) {
        if (\is_string($id)) {
            $this->id = $id;
        } else {
            $this->requestIdGenerator = $id;
        }

        $this->clientIp = $clientIp ?? ($remoteAddress instanceof InetAddress ? $remoteAddress->ip : null);
        $this->uri = \is_string($uri) ? new Uri($uri) : $uri;
        $this->headers = Headers::normalize($headers);

        if ($body !== EMPTY_BODY && $body !== '') {
            $this->body = new RequestBody($body, $this->headers);
        }
    }

    /**
     * Streams the decoded body and its trailers in a 200 response.
     *
     * @throws \LogicException if the request body was already claimed
     */
    public function echo(): Response
    {
        return new Response(body: $this->body->transferBody());
    }

    private function __clone() {}
}
