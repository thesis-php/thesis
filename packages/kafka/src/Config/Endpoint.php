<?php

declare(strict_types=1);

namespace Thesis\Kafka\Config;

use Thesis\Kafka\Exception\InvalidConfiguration;

/**
 * @api
 */
final readonly class Endpoint implements \Stringable
{
    /**
     * @param non-empty-string $host
     * @param int<1, 65535> $port
     */
    public function __construct(
        public string $host,
        public int $port,
    ) {}

    /**
     * @param Endpoint|non-empty-string $endpoint
     * @throws InvalidConfiguration if the address lacks a host or a valid port
     */
    public static function parse(self|string $endpoint): self
    {
        if (\is_string($endpoint)) {
            $endpoint = self::fromString($endpoint);
        }

        return $endpoint;
    }

    /**
     * @param non-empty-string $address `host:port`, an IPv6 host in brackets: `[::1]:9092`
     * @throws InvalidConfiguration if the address lacks a host or a valid port
     */
    public static function fromString(string $address): self
    {
        $colon = strrpos($address, ':');
        $host = $colon === false ? '' : trim(substr($address, 0, $colon), '[]');
        $port = $colon === false ? '' : substr($address, $colon + 1);

        if ($host === '') {
            throw new InvalidConfiguration("No host in the address {$address}.");
        }

        if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            throw new InvalidConfiguration("Invalid port in the address {$address}.");
        }

        return new self($host, (int) $port);
    }

    /**
     * Compares the exact host string and port without resolving the host.
     */
    public function matches(self $endpoint): bool
    {
        return $this->host === $endpoint->host && $this->port === $endpoint->port;
    }

    /**
     * @return non-empty-string
     */
    #[\Override]
    public function __toString(): string
    {
        return "{$this->host}:{$this->port}";
    }
}
