<?php

declare(strict_types=1);

namespace Thesis\Net\Internal\Dns;

/**
 * @internal
 */
final readonly class Response
{
    /**
     * @param int<0, 15> $rcode
     * @param list<non-empty-string> $addresses the addresses of the requested record type, after the server
     *     follows CNAME chains
     * @param non-negative-int $ttl the shortest address or CNAME TTL in seconds, or 0 for an empty address list
     */
    public function __construct(
        public bool $isTruncated,
        public int $rcode,
        public array $addresses,
        public int $ttl,
    ) {}
}
