<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Config;

use Thesis\Net\Acceptor;
use Thesis\Net\ServerTls;

/**
 * A source of connected sockets opened by the application when the HTTP server starts.
 *
 * @api
 */
final readonly class AcceptorEndpoint
{
    /**
     * @var \Closure(): Acceptor
     */
    public \Closure $factory;

    /**
     * @param callable(): Acceptor $factory opens a fresh acceptor for each start attempt, owned by the server
     * @param positive-int|null $maxConnections connection limit for this endpoint, or null to use the config default
     * @param ?TrustedProxy $trustedProxy the peer trusted to supply the client IP and scheme, or null to trust no peer
     */
    public function __construct(
        callable $factory,
        public ?ServerTls $tls = null,
        public ?int $maxConnections = null,
        public ?TrustedProxy $trustedProxy = null,
    ) {
        $this->factory = $factory(...);
    }
}
