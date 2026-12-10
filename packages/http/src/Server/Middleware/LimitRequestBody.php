<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Middleware;

use Thesis\Http\Server\Context;
use Thesis\Http\Server\Middleware;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;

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
        $request->limitBodySize($this->maxBytes);

        return $next();
    }
}
