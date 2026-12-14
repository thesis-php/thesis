<?php

declare(strict_types=1);

namespace Thesis\Net\Internal;

use Thesis\Net\Certificate;
use Thesis\Net\ClientTls;
use Thesis\Net\ServerTls;
use Thesis\Net\TlsVersion;

/**
 * @internal
 */
final readonly class TlsContext
{
    /**
     * @param ?non-empty-string $host the host the socket was connected to
     */
    public static function forClient(ClientTls $tls, ?string $host): self
    {
        $peerName = $tls->peerName ?? $host;

        if ($peerName === null && $tls->verifyPeerName) {
            throw new \LogicException('The socket was not connected to a host name: pass ClientTls::$peerName.');
        }

        $options = array_filter(
            array: [
                'peer_name' => $peerName,
                'verify_peer' => $tls->verifyPeer,
                'verify_peer_name' => $tls->verifyPeerName,
                'allow_self_signed' => false,
                'SNI_enabled' => $peerName !== null,
                'cafile' => $tls->caFile,
                'capath' => $tls->caPath,
                'alpn_protocols' => $tls->alpnProtocols === [] ? null : implode(',', $tls->alpnProtocols),
                'ciphers' => $tls->ciphers,
                ...($tls->certificate === null ? [] : self::certificateOptions($tls->certificate)),
            ],
            callback: static fn(mixed $value) => $value !== null,
        );
        $method = match ($tls->minVersion) {
            TlsVersion::Tls12 => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            TlsVersion::Tls13 => STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        };

        return new self($options, $method, capturesPeerCertificate: true);
    }

    public static function forServer(ServerTls $tls): self
    {
        $verifyClient = $tls->clientCaFile !== null;

        $options = array_filter(
            array: [
                ...self::certificateOptions($tls->certificate),
                'SNI_server_certs' => $tls->sniCertificates === [] ? null : array_map(
                    callback: self::certificateOptions(...),
                    array: $tls->sniCertificates,
                ),
                'alpn_protocols' => $tls->alpnProtocols === [] ? null : implode(',', $tls->alpnProtocols),
                'ciphers' => $tls->ciphers,
                'verify_peer' => $verifyClient,
                'verify_peer_name' => false,
                'cafile' => $tls->clientCaFile,
            ],
            callback: static fn(mixed $value) => $value !== null,
        );
        $method = match ($tls->minVersion) {
            TlsVersion::Tls12 => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER,
            TlsVersion::Tls13 => STREAM_CRYPTO_METHOD_TLSv1_3_SERVER,
        };

        // Accepted sockets share a context. Only a handshake that requires a certificate is sure to write one.
        return new self($options, $method, capturesPeerCertificate: $verifyClient);
    }

    /**
     * @var array<non-empty-string, mixed>
     */
    public array $options;

    /**
     * @param array<non-empty-string, mixed> $options
     */
    private function __construct(
        array $options,
        public int $method,
        public bool $capturesPeerCertificate,
    ) {
        $options['capture_peer_cert'] = $capturesPeerCertificate;
        $options['peer_certificate'] = null;
        $this->options = $options;
    }

    /**
     * @return array<non-empty-string, non-empty-string>
     */
    private static function certificateOptions(Certificate $certificate): array
    {
        // A certificate of SNI_server_certs needs a key file, even if it is the certificate file.
        $options = [
            'local_cert' => $certificate->certFile,
            'local_pk' => $certificate->keyFile ?? $certificate->certFile,
        ];

        if ($certificate->passphrase !== null) {
            $options['passphrase'] = $certificate->passphrase;
        }

        return $options;
    }
}
