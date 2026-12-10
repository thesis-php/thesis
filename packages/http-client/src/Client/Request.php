<?php

declare(strict_types=1);

namespace Thesis\Http\Client;

use Thesis\Http\Body\InMemory;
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
    private string|PendingBody $payload;

    public Uri $uri;

    public Headers $headers;

    /**
     * @param non-empty-string $method
     * @param string|Uri $uri absolute destination URI
     * @param HeadersInput $headers
     * @param string|BodyReader $body payload bytes or an unread stream for one send
     * @throws InvalidUriException if the URI string is invalid
     */
    public function __construct(
        public string $method,
        string|Uri $uri,
        array|Headers $headers = EMPTY_HEADERS,
        string|BodyReader $body = '',
    ) {
        $this->payload = \is_string($body) ? $body : new PendingBody($body);
        $this->uri = \is_string($uri) ? new Uri($uri) : $uri;
        $this->headers = Headers::normalize($headers);
    }

    /**
     * @param non-empty-string $name
     */
    public function withHeader(string $name, string $value): self
    {
        return clone($this, ['headers' => $this->headers->with($name, $value)]);
    }

    /**
     * @param HeadersInput $headers
     */
    public function withHeaders(array|Headers $headers): self
    {
        return clone($this, ['headers' => Headers::normalize($headers)]);
    }

    public function withUri(string|Uri $uri): self
    {
        return clone($this, ['uri' => \is_string($uri) ? new Uri($uri) : $uri]);
    }

    /**
     * @internal
     */
    public function forSend(): self
    {
        if (\is_string($this->payload)) {
            return $this;
        }

        return clone($this, ['payload' => new PendingBody($this->payload->take())]);
    }

    public function canReplayBody(): bool
    {
        return \is_string($this->payload);
    }

    public function takeBody(): BodyReader
    {
        return \is_string($this->payload) ? new InMemory($this->payload) : $this->payload->take();
    }

    /**
     * @internal
     */
    public function closeBody(): void
    {
        if ($this->payload instanceof PendingBody) {
            $this->payload->close();
        }
    }
}
