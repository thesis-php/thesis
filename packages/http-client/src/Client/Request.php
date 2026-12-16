<?php

declare(strict_types=1);

namespace Thesis\Http\Client;

use Thesis\Http\Body\Internal\PendingBody;
use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Uri\InvalidUriException;
use Uri\Rfc3986\Uri;
use const Thesis\Http\EMPTY_HEADERS;

/**
 * @api
 * @phpstan-import-type HeadersInput from Headers
 */
final readonly class Request
{
    private PendingBody $pendingBody;

    /**
     * @var null|string|(\Closure(): BodyReader)
     */
    private null|string|\Closure $replayBody;

    public Uri $uri;

    public Headers $headers;

    /**
     * @param non-empty-string $method
     * @param string|Uri $uri absolute destination URI
     * @param HeadersInput $headers
     * @param string|BodyReader|(\Closure(): BodyReader) $body bytes, a single-use reader or a factory of fresh readers
     * @throws InvalidUriException if the URI string is invalid
     * @throws \ValueError if a header name or value is invalid
     */
    public function __construct(
        public string $method,
        string|Uri $uri,
        array|Headers $headers = EMPTY_HEADERS,
        string|BodyReader|\Closure $body = '',
    ) {
        $this->pendingBody = new PendingBody($body);
        $this->replayBody = $body instanceof BodyReader ? null : $body;
        $this->uri = \is_string($uri) ? new Uri($uri) : $uri;
        $this->headers = Headers::normalize($headers);
    }

    /**
     * @param non-empty-string $name
     * @param string|list<string> $values
     * @throws \ValueError if a header name or value is invalid
     */
    public function withHeader(string $name, string|array $values): self
    {
        return clone($this, ['headers' => $this->headers->with($name, $values)]);
    }

    /**
     * @param HeadersInput $headers
     * @throws \ValueError if a header name or value is invalid
     */
    public function withHeaders(array|Headers $headers): self
    {
        return clone($this, ['headers' => Headers::normalize($headers)]);
    }

    /**
     * @throws InvalidUriException if the URI string is invalid
     */
    public function withUri(string|Uri $uri): self
    {
        return clone($this, ['uri' => \is_string($uri) ? new Uri($uri) : $uri]);
    }

    /**
     * @param string|BodyReader|(\Closure(): BodyReader) $body
     */
    public function withBody(string|BodyReader|\Closure $body): self
    {
        return clone($this, [
            'pendingBody' => new PendingBody($body),
            'replayBody' => $body instanceof BodyReader ? null : $body,
        ]);
    }

    /**
     * Creates an independent attempt without opening a reader. A single-use stream returns null.
     */
    public function tryReplay(): ?self
    {
        return $this->replayBody === null ? null : $this->withBody($this->replayBody);
    }

    /**
     * Transfers this attempt's body to the caller before any factory can suspend.
     *
     * @throws \LogicException if this request or a metadata copy already claimed or closed the body
     * @throws \Throwable if the body factory throws
     */
    public function takeBody(): BodyReader
    {
        return $this->pendingBody->take();
    }

    /**
     * Closes an unclaimed stream shared by all metadata copies. Safe to call repeatedly.
     * Factories remain available for later attempts.
     */
    public function closeBody(): void
    {
        $this->pendingBody->close();
    }
}
