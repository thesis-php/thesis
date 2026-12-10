<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Thesis\Http\Body;
use Thesis\Http\ContentCoding\DecodingFailed;
use Thesis\Http\Cookies;
use Thesis\Http\Headers;
use Thesis\Http\Server\Internal\BodyReadLimits;
use Thesis\Http\Server\Internal\LimitedBody;
use Thesis\Http\Server\Internal\MultipartReader;
use Thesis\Http\Server\Internal\PendingBody;
use Thesis\Http\Status;
use Thesis\Net\Address;
use Thesis\Net\InetAddress;
use Thesis\Net\TlsInfo;
use Uri\InvalidUriException;
use Uri\Rfc3986\Uri;
use function Thesis\exceptionally;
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
        private readonly BodyReadLimits $limits = new BodyReadLimits(),
    ) {
        $this->clientIp = $clientIp ?? ($remoteAddress instanceof InetAddress ? $remoteAddress->ip : null);
        $this->uri = \is_string($uri) ? new Uri($uri) : $uri;
        $this->headers = Headers::normalize($headers);
        $this->pendingBody = new PendingBody($body);
    }

    /**
     * @throws \ValueError if the maximum size is negative
     * @throws \LogicException if the reader has already been taken
     */
    public function limitBodySize(int $maxBytes): void
    {
        $this->limits->limitBodySize($maxBytes);
    }

    /**
     * @throws \ValueError if the minimum rate is not positive
     * @throws \LogicException if the reader has already been taken
     */
    public function requireBodyRate(int $minBytesPerSecond): void
    {
        $this->limits->requireBodyRate($minBytesPerSecond);
    }

    /**
     * Transfers the body to the caller.
     *
     * @throws \LogicException if the request already handed off its body
     */
    public function takeBody(): Body
    {
        $body = $this->pendingBody->take();
        $this->limits->freeze();

        try {
            if ($this->limits->maxBytes !== null) {
                $size = $body->size;

                if ($size === null) {
                    return new LimitedBody($body, $this->limits->maxBytes);
                }

                if ($size > $this->limits->maxBytes) {
                    throw new DecodingFailed('The request body exceeds its byte limit.', Status::CONTENT_TOO_LARGE);
                }
            }

            return $body;
        } catch (\Throwable $error) {
            $body->close();

            throw $error;
        }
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
        $body = $this->takeBody();
        $bytes = $body->readAll($limit);
        $body->close();

        return json_decode(
            json: $bytes,
            associative: $associative,
            depth: $depth,
            flags: $flags | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * Takes the body and decodes application/x-www-form-urlencoded fields with PHP's query rules.
     *
     * @param non-negative-int $limit maximum payload bytes to collect
     * @return QueryParams
     * @throws \LogicException if the body has already been taken or partially read
     * @throws \OverflowException if the payload exceeds the byte limit or PHP's input limits
     * @throws \RuntimeException if PHP locks display_errors on and cannot report nesting overflow
     */
    public function takeUrlEncodedForm(int $limit = Body::DEFAULT_BUFFER_LIMIT): array
    {
        $body = $this->takeBody();
        $bytes = $body->readAll($limit);
        $body->close();

        // PHP only warns about excessive nesting when display_errors is off.
        $display = null;

        if ((bool) \ini_get('display_errors')) {
            $display = ini_set('display_errors', '0');

            if ($display === false) {
                throw new \RuntimeException('Cannot disable display_errors to detect PHP form nesting overflow.');
            }
        }

        try {
            return exceptionally(static function () use ($bytes) {
                parse_str($bytes, $fields);

                /** @var QueryParams $fields */
                return $fields;
            }, E_WARNING);
        } catch (\ErrorException $error) {
            throw new \OverflowException($error->getMessage(), previous: $error);
        } finally {
            if ($display !== null) {
                ini_set('display_errors', $display);
            }
        }
    }

    /**
     * Takes the body immediately. Iteration streams each part and skips its unread bytes before advancing.
     * Malformed input raises InvalidMultipartForm while opening the form, reading a part or advancing.
     *
     * @param positive-int $maxParts
     * @param positive-int $maxHeaderBytes maximum bytes in each part's header section
     * @return \Traversable<int, MultipartPart>
     * @throws \LogicException if the body has already been taken
     * @throws InvalidMultipartForm if the request has no valid multipart/form-data boundary
     */
    public function takeMultipartForm(int $maxParts = 1000, int $maxHeaderBytes = 16 * 1024): \Traversable
    {
        return MultipartReader::parts($this->takeBody(), $this->headers, $maxParts, $maxHeaderBytes);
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
