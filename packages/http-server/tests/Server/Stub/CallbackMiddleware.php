<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Stub;

use Thesis\Http\Server\Context;
use Thesis\Http\Server\Middleware;
use Thesis\Http\Server\Middleware\Pipeline;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;

final readonly class CallbackMiddleware implements Middleware
{
    /**
     * @param \Closure(Request, Context, Pipeline): Response $callback
     */
    public function __construct(
        private \Closure $callback,
    ) {}

    public function handle(Request $request, Context $context, Pipeline $pipeline): Response
    {
        return ($this->callback)($request, $context, $pipeline);
    }
}
