<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Middleware;

use Thesis\Http\Server\Context;
use Thesis\Http\Server\Middleware;
use Thesis\Http\Server\Middleware\Internal\LimitedBody;
use Thesis\Http\Server\Middleware\Internal\RequestBodyTooLarge;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;
use Thesis\Http\Status;

/**
 * Limits the request body seen at this point in the pipeline.
 *
 * @api
 */
final readonly class LimitRequestBody implements Middleware
{
    /**
     * @param non-negative-int $maxBytes
     */
    public function __construct(
        private int $maxBytes,
    ) {}

    public function handle(Request $request, Context $context, callable $next): Response
    {
        $body = $request->takeBody();
        $size = $body->size;

        if ($size !== null) {
            if ($size > $this->maxBytes) {
                $body->close();

                return $context->errorHandler->handleError(Status::CONTENT_TOO_LARGE, $request);
            }

            return $next($request->withBody($body));
        }

        try {
            return $next($request->withBody(new LimitedBody($body, $this->maxBytes)));
        } catch (RequestBodyTooLarge) {
            return $context->errorHandler->handleError(Status::CONTENT_TOO_LARGE, $request);
        }
    }
}
