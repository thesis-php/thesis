<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Middleware;

use Thesis\Http\Server\Context;
use Thesis\Http\Server\Middleware;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;

/**
 * Wraps a request handler with ordered server middleware.
 *
 * @api
 * @phpstan-import-type Handler from \Thesis\Http\Server
 * @phpstan-import-type ClosureHandler from \Thesis\Http\Server
 */
final class Pipeline
{
    private bool $expired = false;

    private bool $running = false;

    private readonly int $index = 1;

    /**
     * @param Handler $handler
     * @param iterable<Middleware> $middleware outermost first
     * @return ClosureHandler the original handler when the iterable is empty
     */
    public static function wrap(callable $handler, iterable $middleware): \Closure
    {
        $handler = $handler(...);
        $layers = iterator_to_array($middleware, preserve_keys: false);

        if ($layers === []) {
            return $handler;
        }

        return static fn(Request $request, Context $context) => new self(
            middleware: $layers,
            handler: $handler,
            request: $request,
            context: $context,
        )->handle($layers[0]);
    }

    /**
     * @param non-empty-list<Middleware> $middleware
     * @param ClosureHandler $handler
     */
    private function __construct(
        private readonly array $middleware,
        private readonly \Closure $handler,
        private readonly Request $request,
        private readonly Context $context,
    ) {}

    private function handle(Middleware $middleware): Response
    {
        try {
            return $middleware->handle($this->request, $this->context, $this);
        } finally {
            $this->expired = true;
        }
    }

    /**
     * Each call starts at the same next layer with the original request.
     *
     * @throws \Throwable if downstream middleware or the handler throws
     * @throws \LogicException if the middleware invocation has ended or a previous call is still running
     */
    public function proceed(?Context $context = null): Response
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
