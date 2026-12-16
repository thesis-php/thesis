<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Thesis\Http\Server\Middleware\Pipeline;

/**
 * @api
 */
interface Middleware
{
    /**
     * Return a response directly or delegate to the next handler for this incoming request.
     * While handle() is running, it can call proceed() again after a previous call returns or throws.
     * Calling proceed() concurrently or after this invocation of handle() ends throws a \LogicException.
     * The caller receives failures from this middleware and the downstream pipeline.
     */
    public function handle(Request $request, Context $context, Pipeline $pipeline): Response;
}
