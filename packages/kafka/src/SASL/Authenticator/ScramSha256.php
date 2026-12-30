<?php

declare(strict_types=1);

namespace Thesis\Kafka\SASL\Authenticator;

use Thesis\Kafka\SASL\Internal\HashAlgorithm;
use Thesis\Kafka\SASL\Internal\ScramAuthenticator;

/**
 * @api
 */
final readonly class ScramSha256 extends ScramAuthenticator
{
    /**
     * @var non-empty-string
     */
    public string $mechanism = 'SCRAM-SHA-256';

    protected function algorithm(): HashAlgorithm
    {
        return HashAlgorithm::Sha256;
    }
}
