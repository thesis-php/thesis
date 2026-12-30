<?php

declare(strict_types=1);

namespace Thesis\Kafka\SASL\Authenticator;

use Thesis\Kafka\SASL\Internal\HashAlgorithm;
use Thesis\Kafka\SASL\Internal\ScramAuthenticator;

/**
 * @api
 */
final readonly class ScramSha512 extends ScramAuthenticator
{
    protected function algorithm(): HashAlgorithm
    {
        return HashAlgorithm::Sha512;
    }
}
