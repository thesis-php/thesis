<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Internal;

use Thesis\Http\Client\Middleware;
use Thesis\Http\Client\Middleware\Pipeline;
use Thesis\Http\Client\Request;
use Thesis\Http\Client\Response;
use Thesis\Http\ContentCoding\Deflate;
use Thesis\Http\ContentCoding\Gzip;
use Thesis\Http\ContentCoding\Internal\HeadersForCoding;
use Thesis\Http\Method;

/**
 * @internal
 */
final readonly class DecodeResponse implements Middleware
{
    /**
     * @param non-negative-int $maxDecodedBytes
     */
    public function __construct(
        private int $maxDecodedBytes,
    ) {}

    public function handle(Request $request, Pipeline $pipeline): Response
    {
        if (!Gzip::isSupported() || $request->headers->has('accept-encoding') || $request->headers->has('range')) {
            return $pipeline->proceed($request);
        }

        $response = $pipeline->proceed($request->withHeader('Accept-Encoding', 'gzip, deflate'));

        if ($request->method === Method::HEAD || \in_array($response->status, [204, 206, 304], strict: true)) {
            return $response;
        }

        $decoder = match (strtolower($response->headers->get('content-encoding') ?? '')) {
            'gzip', 'x-gzip' => new Gzip(),
            'deflate' => new Deflate(),
            default => null,
        };

        if ($decoder === null) {
            return $response;
        }

        return new Response(
            status: $response->status,
            headers: HeadersForCoding::encoded($response->headers)->without('content-encoding', 'content-length'),
            body: $decoder->decode($response->body->takeReader(), $this->maxDecodedBytes),
        );
    }
}
