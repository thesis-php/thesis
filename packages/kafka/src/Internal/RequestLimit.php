<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal;

use Thesis\Async\TimedOut;
use Thesis\Kafka\Exception\RequestTimedOut;
use Time\Duration;
use function Thesis\Async\timeout;

/**
 * The time limit of a request with its retries. It remembers the connection the request last waited on:
 * when the limit ends and that connection was silent all the time, the connection is closed as half-open.
 *
 * @internal
 */
final class RequestLimit
{
    /**
     * Runs $body within $limit.
     *
     * @template T
     * @param callable(self): T $body
     * @return T
     * @throws RequestTimedOut if the limit ends first
     */
    public static function run(Duration $limit, callable $body): mixed
    {
        $requestLimit = new self(nowNs());

        try {
            return timeout($limit, static fn() => $body($requestLimit));
        } catch (TimedOut $timedOut) {
            // Only the timeout() above reaches this catch with its own limit: a nested one is caught at its call.
            if ($timedOut->timeout === $limit) {
                $requestLimit->connection?->closeIfSilentSince($requestLimit->startedAtNs);

                throw new RequestTimedOut($timedOut);
            }

            throw $timedOut;
        }
    }

    public ?Connection $connection = null;

    private function __construct(
        public readonly int $startedAtNs,
    ) {}
}
