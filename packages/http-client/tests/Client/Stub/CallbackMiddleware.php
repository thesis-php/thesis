<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Stub;

use Thesis\Http\Client\Middleware;
use Thesis\Http\Client\Middleware\Pipeline;
use Thesis\Http\Client\Request;
use Thesis\Http\Client\Response;

final readonly class CallbackMiddleware implements Middleware
{
    /**
     * @param \Closure(Request, Pipeline): Response $callback
     */
    public function __construct(
        private \Closure $callback,
    ) {}

    public function handle(Request $request, Pipeline $pipeline): Response
    {
        return ($this->callback)($request, $pipeline);
    }
}
