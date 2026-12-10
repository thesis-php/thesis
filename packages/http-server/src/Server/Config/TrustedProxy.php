<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Config;

use Thesis\Net\Address;
use Thesis\Net\InetAddress;

/**
 * One reverse proxy that overwrites X-Forwarded-For and X-Forwarded-Proto.
 *
 * @api
 */
final readonly class TrustedProxy
{
    /**
     * @throws \ValueError if the proxy address is not an IPv4 or IPv6 literal
     */
    public static function xForwardedFrom(string $ip): self
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new \ValueError('The trusted proxy must have an IPv4 or IPv6 address.');
        }

        return new self((string) inet_pton($ip));
    }

    private function __construct(
        private string $address,
    ) {}

    public function matches(Address $peer): bool
    {
        return $peer instanceof InetAddress && inet_pton($peer->ip) === $this->address;
    }
}
