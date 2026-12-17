<?php

declare(strict_types=1);

namespace Thesis\Kafka\SASL\Internal;

use Thesis\Kafka\Exception\SaslAuthenticationFailed;
use Thesis\Kafka\SASL;

/**
 * @internal
 */
final readonly class PlainSession implements SASL\Session
{
    /**
     * @param non-empty-string $token
     */
    public function __construct(
        private string $token,
    ) {}

    public function start(): SASL\Exchange
    {
        return SASL\Exchange::done($this->token);
    }

    public function challenge(int $step, string $bytes): SASL\Exchange
    {
        throw new SaslAuthenticationFailed('PLAIN does not support challenges.');
    }
}
