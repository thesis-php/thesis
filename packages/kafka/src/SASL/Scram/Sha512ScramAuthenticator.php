<?php

declare(strict_types=1);

namespace Thesis\Kafka\SASL\Scram;

use Thesis\Kafka\SASL\Internal\HashAlgorithm;
use Thesis\Kafka\SASL\Internal\ScramAuthenticator;

/**
 * @api
 */
final readonly class Sha512ScramAuthenticator extends ScramAuthenticator
{
    protected function algorithm(): HashAlgorithm
    {
        return HashAlgorithm::Sha512;
    }
}
