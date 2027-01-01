<?php

declare(strict_types=1);

namespace Thesis\Kafka\SASL\Authenticator;

use Thesis\Kafka\SASL\Authenticator;
use Thesis\Kafka\SASL\Internal\PlainSession;
use Thesis\Kafka\SASL\Session;

/**
 * @api
 */
final readonly class Plain implements Authenticator
{
    /**
     * @param non-empty-string $username
     * @param non-empty-string $password
     * @param string $zid the authorization identity, or empty to act as $username
     */
    public function __construct(
        private string $username,
        private string $password,
        private string $zid = '',
    ) {}

    /**
     * @var non-empty-string
     */
    public string $mechanism = 'PLAIN';

    public function authenticate(): Session
    {
        return new PlainSession("{$this->zid}\0{$this->username}\0{$this->password}");
    }
}
