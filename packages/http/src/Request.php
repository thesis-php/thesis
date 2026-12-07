<?php

declare(strict_types=1);

namespace Thesis\Http;

use Thesis\Http\Server\Internal\PendingBody;
use Thesis\Net\Address;
use Thesis\Net\InetAddress;
use Thesis\Net\TlsInfo;
use Uri\InvalidUriException;
use Uri\Rfc3986\Uri;

/**
 * Incoming HTTP request.
 *
 * @api
 * @phpstan-type QueryParams array<array-key, string|QueryParams>
 * @phpstan-import-type HeadersInput from Headers
 */
final class Request
{
    public readonly ?string $clientIp;

    public readonly Headers $headers;

    private readonly PendingBody $pendingBody;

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
     * @throws InvalidUriException if the URI string is invalid
     */
    public function __construct(
        public readonly string $method,
        string|Uri $uri,
        array|Headers $headers = EMPTY_HEADERS,
        string|Body $body = EMPTY_BODY,
        public readonly ?Address $localAddress = null,
        public readonly ?Address $remoteAddress = null,
        public readonly ?TlsInfo $tls = null,
        ?string $clientIp = null,
    ) {
        $this->clientIp = $clientIp ?? ($remoteAddress instanceof InetAddress ? $remoteAddress->ip : null);
        $this->uri = \is_string($uri) ? new Uri($uri) : $uri;
        $this->headers = Headers::normalize($headers);
        $this->pendingBody = new PendingBody($body);
    }

    /**
     * Transfers the body to the caller.
     *
     * @throws \LogicException if the request already handed off its body
     */
    public function takeBody(): Body
    {
        return $this->pendingBody->take();
    }

    /**
     * Takes the body and decodes the whole payload as JSON.
     * If you need trailers, use takeBody() and read the body to the end before calling trailers().
     *
     * @param int<1, 2147483647> $depth
     * @param non-negative-int $limit maximum payload bytes to collect
     * @throws \LogicException if the body has already been taken or partially read
     * @throws \OverflowException if the payload exceeds the limit
     * @throws \JsonException if decoding fails
     */
    public function takeJson(
        bool $associative = true,
        int $depth = 512,
        int $flags = 0,
        int $limit = Body::DEFAULT_BUFFER_LIMIT,
    ): mixed {
        return $this->pendingBody->takeJson($associative, $depth, $flags, $limit);
    }

    /**
     * Takes the body and decodes application/x-www-form-urlencoded fields with PHP's query rules.
     *
     * @param non-negative-int $limit maximum payload bytes to collect
     * @return QueryParams
     * @throws \LogicException if the body has already been taken or partially read
     * @throws \OverflowException if the payload exceeds the byte limit or PHP's input limits
     */
    public function takeUrlEncodedForm(int $limit = Body::DEFAULT_BUFFER_LIMIT): array
    {
        $body = $this->takeBody();
        $bytes = $body->readAll($limit);
        $body->close();

        // parse_str() warns and drops fields when a PHP input limit is exceeded.
        set_error_handler(static function (int $level, string $message): never {
            throw new \OverflowException($message);
        }, E_WARNING);

        try {
            parse_str($bytes, $fields);
        } finally {
            restore_error_handler();
        }

        /** @var QueryParams $fields */
        return $fields;
    }

    /**
     * Transfers the request body and its trailers to a streaming 200 response.
     *
     * @throws \LogicException if the request already handed off its body
     */
    public function echo(): Response
    {
        return new Response(body: $this->takeBody());
    }

    private function __clone() {}
}
