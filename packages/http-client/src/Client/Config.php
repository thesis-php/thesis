<?php

declare(strict_types=1);

namespace Thesis\Http\Client;

use Thesis\Net\ClientTls;

/**
 * @api
 */
final readonly class Config
{
    /**
     * @param positive-int $maxConnectionsPerOrigin simultaneous exchanges per scheme, host and port
     * @param non-negative-int $maxIdleConnections sockets retained between requests, zero disables reuse
     * @param positive-int $maxResponseHeadBytes combined limit for informational and final response heads
     * @param non-negative-int $maxDecodedBytes maximum bytes produced by automatic decompression per response
     */
    public function __construct(
        public ClientTls $tls = new ClientTls(),
        public int $maxConnectionsPerOrigin = 10,
        public int $maxIdleConnections = 32,
        public int $maxResponseHeadBytes = 64 * 1024,
        public int $maxDecodedBytes = PHP_INT_MAX,
    ) {}
}
