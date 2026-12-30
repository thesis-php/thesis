<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal\Connection;

use Thesis\Kafka\Protocol\Generated;

/**
 * @internal
 * @template T of Generated\Response
 */
final readonly class Call
{
    /**
     * @param Generated\Request<T> $request
     * @param ?non-negative-int $requestVersion the version negotiated with the broker if null
     * @param ?non-negative-int $responseVersion the request version if null
     */
    public function __construct(
        public Generated\Request $request,
        public ?int $requestVersion = null,
        public ?int $responseVersion = null,
    ) {}
}
