<?php

declare(strict_types=1);

namespace Thesis\Http;

use Thesis\Async\Cancelled;
use Thesis\Http\Client\Config;
use Thesis\Http\Client\Internal\DecodeResponse;
use Thesis\Http\Client\Internal\Http1Transport;
use Thesis\Http\Client\Middleware;
use Thesis\Http\Client\Middleware\Pipeline;
use Thesis\Http\Client\Request;
use Thesis\Http\Client\Response;
use Thesis\Io\IoException;
use Thesis\Net\ClientTls;
use Thesis\Net\Socket;

/**
 * @api
 */
final readonly class Client
{
    /**
     * @var \Closure(Request): Response
     */
    private \Closure $transport;

    /**
     * @var list<Middleware>
     */
    private array $middleware;

    /**
     * @var \Closure(Request): Response
     */
    private \Closure $dispatch;

    /**
     * @param iterable<Middleware> $middleware outermost first
     * @param null|callable(non-empty-string, int<0, 65535>, ?ClientTls): Socket $connector opens a socket to the origin
     */
    public function __construct(
        public Config $config = new Config(),
        iterable $middleware = [],
        ?callable $connector = null,
    ) {
        $transport = new Http1Transport($config, $connector);
        $this->transport = Pipeline::wrap($transport->send(...), [new DecodeResponse($config->maxDecodedBytes)]);
        $this->middleware = iterator_to_array($middleware, preserve_keys: false);
        $this->dispatch = Pipeline::wrap($this->transport, $this->middleware);
    }

    /**
     * Returns when the final headers arrive. The caller owns the response body.
     * If sending fails, the peer may already have received some or all of the request.
     *
     * @throws IoException if connecting, uploading the request or reading the response headers fails
     * @throws \ValueError if the request cannot be sent over HTTP/1
     * @throws \LogicException if a single-use body was already claimed or closed
     * @throws Cancelled if cancellation interrupts the exchange
     * @throws \Throwable if middleware, a custom connector or the request body factory throws
     */
    public function send(Request $request): Response
    {
        $request = $request->tryReplay() ?? $request->withBody($request->takeBody());

        try {
            return ($this->dispatch)($request);
        } finally {
            $request->closeBody();
        }
    }

    /**
     * @no-named-arguments
     */
    public function withAppendedMiddleware(Middleware ...$middleware): self
    {
        $middleware = [...$this->middleware, ...$middleware];

        return clone($this, [
            'middleware' => $middleware,
            'dispatch' => Pipeline::wrap($this->transport, $middleware),
        ]);
    }

    /**
     * @no-named-arguments
     */
    public function withPrependedMiddleware(Middleware ...$middleware): self
    {
        $middleware = [...$middleware, ...$this->middleware];

        return clone($this, [
            'middleware' => $middleware,
            'dispatch' => Pipeline::wrap($this->transport, $middleware),
        ]);
    }
}
