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
     * @throws \ValueError if a limit is outside its range
     */
    public function __construct(
        public ClientTls $tls = new ClientTls(),
        public int $maxConnectionsPerOrigin = 10,
        public int $maxIdleConnections = 32,
        public int $maxResponseHeadBytes = 64 * 1024,
        public int $maxDecodedBytes = PHP_INT_MAX,
    ) {
        self::checkMinimum('maxConnectionsPerOrigin', $maxConnectionsPerOrigin, 1);
        self::checkMinimum('maxIdleConnections', $maxIdleConnections, 0);
        self::checkMinimum('maxResponseHeadBytes', $maxResponseHeadBytes, 1);
        self::checkMinimum('maxDecodedBytes', $maxDecodedBytes, 0);
    }

    private static function checkMinimum(string $name, int $value, int $minimum): void
    {
        if ($value < $minimum) {
            throw new \ValueError("{$name} must be at least {$minimum}.");
        }
    }
}
