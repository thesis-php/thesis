<?php

declare(strict_types=1);

namespace Thesis\Kafka\Exception;

use Thesis\Kafka\Exception;
use Thesis\Kafka\Protocol\Generated;

/**
 * @api
 */
final class NoCompatibleRequestVersion extends Exception
{
    public function __construct(
        public readonly Generated\ApiKey $key,
    ) {
        $range = $key->clientVersionRange();

        parent::__construct(
            message: "The broker supports no version of API key {$key->name} ({$key->value})"
                . " that the client supports: {$range->min} to {$range->max}.",
        );
    }
}
