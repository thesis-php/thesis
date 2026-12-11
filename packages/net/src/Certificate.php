<?php

declare(strict_types=1);

namespace Thesis\Net;

/**
 * The certificate and its private key are stored in PEM files.
 *
 * @api
 */
final readonly class Certificate
{
    /**
     * @param non-empty-string $certFile the certificate followed by its intermediate CAs, may contain the key too
     * @param ?non-empty-string $keyFile the private key, if it is not in $certFile
     * @param ?non-empty-string $passphrase the passphrase for an encrypted private key
     */
    public function __construct(
        public string $certFile,
        public ?string $keyFile = null,
        #[\SensitiveParameter]
        public ?string $passphrase = null,
    ) {}
}
