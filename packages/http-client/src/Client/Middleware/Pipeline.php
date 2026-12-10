<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Middleware;

use Thesis\Http\Client\Middleware;
use Thesis\Http\Client\Request;
use Thesis\Http\Client\Response;

/**
 * Wraps a request handler with ordered client middleware.
 *
 * @api
 * @phpstan-type HandlerClosure \Closure(Request): Response
 */
final class Pipeline
{
    private bool $expired = false;

    private bool $running = false;

    private readonly int $index = 1;

    /**
     * @param HandlerClosure $handler
     * @param iterable<Middleware> $middleware outermost first
     * @return HandlerClosure the original handler when the iterable is empty
     */
    public static function wrap(\Closure $handler, iterable $middleware): \Closure
    {
        $layers = iterator_to_array($middleware, preserve_keys: false);

        if ($layers === []) {
            return $handler;
        }

        return static function (Request $request) use ($layers, $handler) {
            $pipeline = new self($layers, $handler);

            return $pipeline->handle($layers[0], $request);
        };
    }

    /**
     * @param non-empty-list<Middleware> $middleware
     * @param HandlerClosure $handler
     */
    private function __construct(
        private readonly array $middleware,
        private readonly \Closure $handler,
    ) {}

    private function handle(Middleware $middleware, Request $request): Response
    {
        try {
            return $middleware->handle($request, $this);
        } finally {
            $this->expired = true;
        }
    }

    /**
     * Each call starts at the same next layer.
     *
     * @throws \Throwable if downstream middleware or the handler throws
     * @throws \LogicException if the middleware invocation has ended or a previous call is still running
     */
    public function proceed(Request $request): Response
    {
        if ($this->expired) {
            throw new \LogicException('The middleware invocation has ended.');
        }

        if ($this->running) {
            throw new \LogicException('The next handler is already running.');
        }

        $this->running = true;

        try {
            $middleware = $this->middleware[$this->index] ?? null;

            if ($middleware === null) {
                return ($this->handler)($request);
            }

            $next = clone($this, [
                'index' => $this->index + 1,
                'running' => false,
            ]);

            return $next->handle($middleware, $request);
        } finally {
            $this->running = false;
            $request->closeBody();
        }
    }

    private function __clone() {}
}
