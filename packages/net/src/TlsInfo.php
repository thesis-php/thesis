<?php

declare(strict_types=1);

namespace Thesis\Net;

/**
 * What the TLS handshake agreed on, in {@see Socket::$tls}.
 *
 * @api
 */
final readonly class TlsInfo
{
    /**
     * @param string $protocol `TLSv1.3`, `TLSv1.2`
     * @param string $cipher `TLS_AES_256_GCM_SHA384`
     * @param ?string $alpnProtocol the protocol negotiated with the peer, or null if ALPN selected no protocol
     * @param ?\OpenSSLCertificate $peerCertificate the server certificate on clients. On servers, the client
     *     certificate if {@see ServerTls::$clientCaFile} requires one, otherwise null.
     */
    public function __construct(
        public string $protocol,
        public string $cipher,
        public ?string $alpnProtocol,
        public ?\OpenSSLCertificate $peerCertificate,
    ) {}
}
