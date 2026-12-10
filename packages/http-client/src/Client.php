<?php

declare(strict_types=1);

namespace Thesis\Http;

use Thesis\Http\Client\Internal\Http1Transport;
use Thesis\Http\Client\Middleware;
use Thesis\Http\Client\Next;
use Thesis\Http\Client\Request;
use Thesis\Http\Client\Response;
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
    private \Closure $dispatch;

    /**
     * @param iterable<Middleware> $middleware outermost first
     * @param positive-int $maxConnectionsPerOrigin
     * @param non-negative-int $maxIdleConnections
     * @param null|callable(non-empty-string, int<0, 65535>, ?ClientTls): Socket $connector opens a socket to the origin
     * @param positive-int $maxResponseHeadBytes combined limit for informational heads and the final head per exchange
     */
    public function __construct(
        iterable $middleware = [],
        ClientTls $tls = new ClientTls(),
        int $maxConnectionsPerOrigin = 10,
        int $maxIdleConnections = 32,
        ?callable $connector = null,
        int $maxResponseHeadBytes = 64 * 1024,
    ) {
        $transport = new Http1Transport(
            tls: $tls,
            maxConnectionsPerOrigin: $maxConnectionsPerOrigin,
            maxIdleConnections: $maxIdleConnections,
            connector: $connector,
            maxResponseHeadBytes: $maxResponseHeadBytes,
        );
        $this->dispatch = Next::wrap($transport->send(...), $middleware);
    }

    /**
     * Returns when the final headers arrive. The caller owns the response body.
     *
     * @throws \Throwable if middleware or the exchange fails
     */
    public function send(Request $request): Response
    {
        $request = $request->forSend();

        try {
            return ($this->dispatch)($request);
        } finally {
            $request->closeBody();
        }
    }
}
