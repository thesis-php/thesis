<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Middleware;

use Thesis\Http\ContentCoding\Internal\HeadersForCoding;
use Thesis\Http\ContentEncoder;
use Thesis\Http\Method;
use Thesis\Http\Server\Context;
use Thesis\Http\Server\Middleware;
use Thesis\Http\Server\Middleware\Internal\Codings;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;
use Thesis\Http\Status;

/**
 * Negotiates content coding for complete response bodies.
 *
 * @api
 */
final readonly class EncodeResponse implements Middleware
{
    private const array EXCLUDED_STATUSES = [
        Status::NO_CONTENT,
        Status::RESET_CONTENT,
    ];

    /**
     * @var Codings<ContentEncoder>
     */
    private Codings $encoders;

    /**
     * @param iterable<ContentEncoder> $encoders in server preference order
     * @throws \InvalidArgumentException if a coding name is invalid or already registered
     */
    public function __construct(iterable $encoders)
    {
        $this->encoders = new Codings($encoders);
    }

    public function handle(Request $request, Context $context, callable $next): Response
    {
        $response = $next();

        if ($response->status < Status::OK || \in_array($response->status, self::EXCLUDED_STATUSES, strict: true)) {
            return $response;
        }

        if ($request->method === Method::CONNECT && $response->status < Status::MULTIPLE_CHOICES) {
            return $response;
        }

        $supportsRanges = $response->headers->get('accept-ranges') === 'bytes';
        $rangeRequest = $supportsRanges && $request->method === Method::GET
            && strncasecmp($request->headers->get('range') ?? '', 'bytes=', 6) === 0;
        $allowEncoding = !$rangeRequest && $response->status !== Status::PARTIAL_CONTENT
            && !$response->headers->has('content-range');
        $encoder = $this->negotiate($request->headers->get('accept-encoding') ?? '', $allowEncoding);

        // A pre-encoded error page cannot make the requested file representation acceptable.
        if ($response->headers->has('content-encoding')
            && !($rangeRequest && $response->status === Status::PRECONDITION_FAILED && $encoder === null)) {
            return $response;
        }

        // The encoded variant has a weak validator, so only the wildcard can satisfy If-Match.
        $match = $request->headers->get('if-match');

        if ($encoder instanceof ContentEncoder && $match !== null && trim($match) !== '*'
            && $response->headers->has('etag')
            && \in_array($request->method, [Method::GET, Method::HEAD], strict: true)
            && \in_array($response->status, [Status::OK, Status::NOT_MODIFIED], strict: true)) {
            $originalVary = $response->headers->all('vary');
            $response = $context->errorHandler->handleError(Status::PRECONDITION_FAILED, $request);

            foreach ($originalVary as $value) {
                $response = $response->withAddedHeader('vary', $value);
            }

            if ($response->headers->has('content-encoding')) {
                return $response;
            }
        }

        $vary = $response->headers->get('vary');

        if ($supportsRanges && !self::variesOn($vary ?? '', 'range')) {
            $response = $response->withAddedHeader('vary', 'Range');
        }

        if (!self::variesOn($vary ?? '', 'accept-encoding')) {
            $response = $response->withAddedHeader('vary', 'Accept-Encoding');
        }

        if ($encoder === null) {
            return new Response(
                status: Status::NOT_ACCEPTABLE,
                headers: ['vary' => $response->headers->all('vary')],
            );
        }

        if ($encoder === false) {
            return $response;
        }

        $response = $response
            ->withHeaders(HeadersForCoding::encoded($response->headers))
            ->withoutHeader('content-length')
            ->withHeader('content-encoding', $encoder->names[0])
        ;

        if ($request->method === Method::HEAD || $response->status === Status::NOT_MODIFIED) {
            return $response->withBody('');
        }

        $body = $response->takeBody();

        try {
            $encoded = $encoder->encode($body);
        } catch (\Throwable $error) {
            $body->close();

            throw $error;
        }

        return $response->withBody($encoded);
    }

    private static function variesOn(string $field, string $header): bool
    {
        foreach (explode(',', strtolower($field)) as $name) {
            $name = trim($name);

            if ($name === '*' || $name === $header) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return ContentEncoder|false|null false for identity, null if no representation is acceptable
     */
    private function negotiate(string $field, bool $allowEncoding): null|ContentEncoder|false
    {
        if ($field === '') {
            return false;
        }

        $weights = $this->parseWeights($field);
        $wildcard = $weights['*'] ?? null;
        $identity = $weights['identity'] ?? null;
        $best = null;
        $highest = 0.0;

        if ($allowEncoding) {
            foreach ($this->encoders->byName as $name => $encoder) {
                $weight = $weights[$name] ?? $wildcard ?? 0.0;

                if ($weight > $highest) {
                    $best = $encoder;
                    $highest = $weight;
                }
            }
        }

        if ($best !== null && $highest >= ($identity ?? 0.0)) {
            return $best;
        }

        // Without an explicit identity weight, only *;q=0 excludes the original body.
        if ($identity === 0.0 || ($identity === null && $wildcard === 0.0)) {
            return null;
        }

        return false;
    }

    /**
     * @return array<string, float>
     */
    private function parseWeights(string $field): array
    {
        $weights = [];

        foreach (explode(',', strtolower($field)) as $item) {
            $parts = explode(';', $item, 2);
            $token = trim($parts[0]);
            $coding = $this->encoders->canonical($token) ?? $token;

            $weight = 1.0;

            if (isset($parts[1])) {
                $weight = preg_match('/^q=(0(?:\.[0-9]{0,3})?|1(?:\.0{0,3})?)$/D', trim($parts[1]), $match) === 1
                    ? (float) $match[1]
                    : 0.0;
            }

            $weights[$coding] = max($weight, $weights[$coding] ?? 0.0);
        }

        return $weights;
    }
}
