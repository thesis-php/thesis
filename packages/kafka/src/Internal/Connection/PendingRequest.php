<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal\Connection;

use Thesis\Async\Deferred;
use Thesis\Kafka\Protocol\Generated;

/**
 * @internal
 * @template R of Generated\Response
 */
final readonly class PendingRequest
{
    /**
     * @param Generated\Request<R> $request
     * @param Deferred<R> $deferred
     * @param non-negative-int $requestVersion
     * @param non-negative-int $responseVersion
     */
    public function __construct(
        public Generated\Request $request,
        public Deferred $deferred,
        public int $requestVersion,
        public int $responseVersion,
    ) {}
}
