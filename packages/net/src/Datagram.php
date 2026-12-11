<?php

declare(strict_types=1);

namespace Thesis\Net;

/**
 * A UDP message and the address it came from.
 *
 * @api
 */
final readonly class Datagram
{
    public function __construct(
        public string $bytes,
        public InetAddress $sender,
    ) {}
}
