<?php

declare(strict_types=1);

namespace Thesis\Kafka\SASL\Internal;

/**
 * @internal
 */
enum HashAlgorithm: string
{
    case Sha256 = 'sha256';
    case Sha512 = 'sha512';
}
