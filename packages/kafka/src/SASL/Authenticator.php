<?php

declare(strict_types=1);

namespace Thesis\Kafka\SASL;

/**
 * @api
 */
interface Authenticator
{
    /**
     * @var non-empty-string
     */
    public string $mechanism { get; }

    public function authenticate(): Session;
}
