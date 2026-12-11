<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Thesis\Http\Body\Chunks;
use Thesis\Http\Body\Internal\PendingBody;
use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Http\SetCookie;
use Thesis\Http\Status;
use const Thesis\Http\EMPTY_BODY;
use const Thesis\Http\EMPTY_HEADERS;

/**
 * Outgoing HTTP response. Metadata copies share one body handoff.
 *
 * @api
 * @phpstan-import-type GeneratorChunks from Chunks
 * @phpstan-import-type HeadersInput from Headers
 * @phpstan-import-type StatusCode from Status
 */
final readonly class Response
{
    /**
     * @param StatusCode $status
     */
    public static function text(string|BodyReader $body, int $status = Status::OK): self
    {
        /** @var Headers $headers */
        static $headers = new Headers(['Content-Type' => 'text/plain; charset=utf-8']);

        return new self(status: $status, headers: $headers, body: $body);
    }

    /**
     * @param StatusCode $status
     */
    public static function html(string|BodyReader $body, int $status = Status::OK): self
    {
        /** @var Headers $headers */
        static $headers = new Headers(['Content-Type' => 'text/html; charset=utf-8']);

        return new self(status: $status, headers: $headers, body: $body);
    }

    /**
     * @param StatusCode $status
     * @throws \JsonException if the value cannot be encoded
     */
    public static function json(mixed $value, int $status = Status::OK): self
    {
        /** @var Headers $headers */
        static $headers = new Headers(['Content-Type' => 'application/json']);

        return new self(status: $status, headers: $headers, body: json_encode($value, JSON_THROW_ON_ERROR));
    }

    /**
     * @param GeneratorChunks|iterable<string>|\Closure(): GeneratorChunks $chunks
     */
    public static function eventStream(\Generator|iterable|\Closure $chunks): self
    {
        /** @var Headers $headers */
        static $headers = new Headers([
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
        ]);

        return new self(headers: $headers, body: new Chunks($chunks));
    }

    /**
     * 301: The resource has moved permanently. A client may follow a POST with a GET.
     */
    public static function movedPermanently(string $location): self
    {
        return new self(status: Status::MOVED_PERMANENTLY, headers: ['Location' => $location]);
    }

    /**
     * 302: The resource is temporarily available elsewhere. A client may follow a POST with a GET.
     */
    public static function found(string $location): self
    {
        return new self(status: Status::FOUND, headers: ['Location' => $location]);
    }

    /**
     * 303: Directs the client to retrieve another resource, for example to GET the result of a POST.
     */
    public static function seeOther(string $location): self
    {
        return new self(status: Status::SEE_OTHER, headers: ['Location' => $location]);
    }

    /**
     * 307: The resource is temporarily available elsewhere.
     * The client keeps the method and body when following the redirect.
     */
    public static function temporaryRedirect(string $location): self
    {
        return new self(status: Status::TEMPORARY_REDIRECT, headers: ['Location' => $location]);
    }

    /**
     * 308: The resource has moved permanently. A client following the redirect preserves the method and body.
     */
    public static function permanentRedirect(string $location): self
    {
        return new self(status: Status::PERMANENT_REDIRECT, headers: ['Location' => $location]);
    }

    public Headers $headers;

    private PendingBody $pendingBody;

    /**
     * @param StatusCode $status
     * @param HeadersInput $headers
     */
    public function __construct(
        public int $status = Status::OK,
        array|Headers $headers = EMPTY_HEADERS,
        string|BodyReader $body = EMPTY_BODY,
    ) {
        $this->headers = Headers::normalize($headers);
        $this->pendingBody = new PendingBody($body);
    }

    /**
     * @param StatusCode $status
     */
    public function withStatus(int $status): self
    {
        return clone($this, ['status' => $status]);
    }

    /**
     * @param HeadersInput $headers
     */
    public function withHeaders(array|Headers $headers): self
    {
        return clone($this, ['headers' => Headers::normalize($headers)]);
    }

    /**
     * Appends the supplied lines after any existing lines of each field.
     *
     * @param HeadersInput $headers
     */
    public function withAddedHeaders(array|Headers $headers): self
    {
        return $this->withHeaders($this->headers->withAddedHeaders($headers));
    }

    /**
     * @param non-empty-string $name
     * @param string|list<string> $values
     */
    public function withHeader(string $name, string|array $values): self
    {
        return $this->withHeaders($this->headers->with($name, $values));
    }

    /**
     * @param non-empty-string $name
     * @param string|list<string> $values
     */
    public function withAddedHeader(string $name, string|array $values): self
    {
        return $this->withHeaders($this->headers->withAdded($name, $values));
    }

    public function withAddedCookie(SetCookie $cookie): self
    {
        return $this->withAddedHeader('set-cookie', $cookie->toString());
    }

    public function withoutHeader(string $name): self
    {
        return $this->withHeaders($this->headers->without($name));
    }

    /**
     * Transfers the body to the caller. All metadata copies share this single handoff.
     *
     * @throws \LogicException if this message or a copy has already handed off the body
     */
    public function takeBody(): BodyReader
    {
        return $this->pendingBody->take();
    }

    public function withBody(string|BodyReader $body): self
    {
        return clone($this, ['pendingBody' => new PendingBody($body)]);
    }
}
