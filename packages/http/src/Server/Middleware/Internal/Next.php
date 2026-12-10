<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Middleware\Internal;

use Thesis\Http\Server\Context;
use Thesis\Http\Server\Middleware;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;

/**
 * @internal
 * @phpstan-import-type HandlerClosure from \Thesis\Http\Server
 */
final class Next
{
    private bool $expired = false;

    private bool $running = false;

    private readonly int $index;

    /**
     * @param non-empty-list<Middleware> $middleware
     * @param HandlerClosure $handler
     */
    public function __construct(
        private readonly array $middleware,
        private readonly \Closure $handler,
        private readonly Request $request,
        private readonly Context $context,
    ) {
        $this->index = 1;
    }

    public function handle(Middleware $middleware): Response
    {
        try {
            return $middleware->handle($this->request, $this->context, $this);
        } finally {
            $this->expired = true;
        }
    }

    /**
     * @throws \LogicException if the middleware invocation has ended or a previous call is still running
     */
    public function __invoke(?Context $context = null): Response
    {
        if ($this->expired) {
            throw new \LogicException('The middleware invocation has ended.');
        }

        if ($this->running) {
            throw new \LogicException('The next handler is already running.');
        }

        $this->running = true;

        try {
            $context ??= $this->context;
            $middleware = $this->middleware[$this->index] ?? null;

            if ($middleware === null) {
                return ($this->handler)($this->request, $context);
            }

            $next = clone($this, [
                'index' => $this->index + 1,
                'running' => false,
                'context' => $context,
            ]);

            return $next->handle($middleware);
        } finally {
            $this->running = false;
        }
    }

    private function __clone() {}
}
