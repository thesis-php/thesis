<?php

declare(strict_types=1);

namespace Thesis\Kafka\Config;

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
     * @throws \UnexpectedValueException if the host or the port is missing or the port is out of range
     */
    public static function fromString(string $address): self
    {
        $colon = strrpos($address, ':');
        $host = $colon === false ? '' : trim(substr($address, 0, $colon), '[]');
        $port = $colon === false ? '' : substr($address, $colon + 1);

        if ($host === '') {
            throw new \UnexpectedValueException("No host in the address {$address}.");
        }

        if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            throw new \UnexpectedValueException("Invalid port in the address {$address}.");
        }

        return new self($host, (int) $port);
    }

    public function matches(self $endpoint): bool
    {
        return $this->host === $endpoint->host;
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
