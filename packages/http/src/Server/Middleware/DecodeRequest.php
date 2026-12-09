<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Middleware;

use Thesis\Http\Body;
use Thesis\Http\ContentCoding\DecodingFailed;
use Thesis\Http\ContentDecoder;
use Thesis\Http\Server\Context;
use Thesis\Http\Server\Middleware;
use Thesis\Http\Server\Middleware\Internal\Codings;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;
use Thesis\Http\Status;

/**
 * Decodes configured content codings as the handler reads them.
 *
 * @api
 */
final readonly class DecodeRequest implements Middleware
{
    /**
     * @var Codings<ContentDecoder>
     */
    private Codings $decoders;

    /**
     * @param iterable<ContentDecoder> $decoders
     * @param non-negative-int $maxDecodedBytes
     * @param non-negative-int $maxLayers
     * @throws \InvalidArgumentException if a coding name is invalid or already registered
     */
    public function __construct(
        iterable $decoders,
        private int $maxDecodedBytes = Body::DEFAULT_BUFFER_LIMIT,
        private int $maxLayers = 4,
    ) {
        $this->decoders = new Codings($decoders);
    }

    public function handle(Request $request, Context $context, callable $next): Response
    {
        $encoding = $request->headers->get('content-encoding');

        if ($encoding === null) {
            return $next();
        }

        $layers = [];

        foreach (explode(',', $encoding) as $token) {
            $token = trim($token);

            if ($token === '' || strcasecmp($token, 'identity') === 0) {
                continue;
            }

            $decoder = $this->decoders->byName[$this->decoders->canonical($token) ?? ''] ?? null;

            if ($decoder === null || \count($layers) >= $this->maxLayers) {
                return $context
                    ->errorHandler
                    ->handleError(Status::UNSUPPORTED_MEDIA_TYPE, $request)
                    ->withHeader('accept-encoding', implode(', ', array_keys($this->decoders->byName)))
                ;
            }

            $layers[] = $decoder;
        }

        if ($layers === []) {
            return $next();
        }

        $headers = $request->headers->without('content-encoding', 'content-length', 'content-digest', 'repr-digest');
        $body = $request->takeBody();

        try {
            foreach (array_reverse($layers) as $decoder) {
                try {
                    $body = $decoder->decode($body, $this->maxDecodedBytes);
                } catch (\Throwable $error) {
                    $body->close();

                    throw $error;
                }
            }

            return $next($request->withHeaders($headers)->withBody($body));
        } catch (DecodingFailed $error) {
            return $context->errorHandler->handleError($error->status, $request);
        }
    }
}
