<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal;

use Thesis\Async\Once;
use Thesis\Async\TimedOut;
use Thesis\Kafka\Exception;
use Thesis\Kafka\NetworkException;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Protocol\Errors;
use Thesis\Kafka\Protocol\Generated;
use Time\Duration;
use function Thesis\Async\delay;
use function Thesis\Async\timeout;

/**
 * @internal
 */
final class Coordinator
{
    private const array RETRIABLE = [
        ErrorCode::NotCoordinator,
        ErrorCode::CoordinatorNotAvailable,
        ErrorCode::CoordinatorLoadInProgress,
    ];

    /**
     * @var ?Once<non-negative-int>
     */
    private ?Once $discovery = null;

    /**
     * @param non-empty-string $key
     */
    public function __construct(
        private readonly string $key,
        private readonly Cluster $cluster,
        private readonly ContextLogger $logger,
        private readonly Duration $requestTimeout,
        private readonly Duration $sessionTimeout,
        private readonly bool $transaction = false,
    ) {}

    /**
     * Discovery, retries and backoff share a deadline. The coordinator may
     * also hold a join or sync for the whole rebalance timeout.
     *
     * @template T of Generated\Response
     * @param Generated\Request<T> $request
     * @return T
     * @throws Exception
     */
    public function request(Generated\Request $request, ?Duration $hold = null): Generated\Response
    {
        $budget = $request instanceof Generated\OffsetCommitRequest || $request instanceof Generated\LeaveGroupRequest
            ? $this->requestTimeout
            : $this->sessionTimeout;

        $attemptTimeout = $hold === null ? $this->requestTimeout : $this->requestTimeout->add($hold);
        $limit = $hold === null ? $budget : $budget->add($hold);

        try {
            return timeout($limit, fn() => $this->send($request, $attemptTimeout));
        } catch (TimedOut $error) {
            throw new Exception\RequestTimedOut($error);
        }
    }

    /**
     * @template T of Generated\Response
     * @param Generated\Request<T> $request
     * @return T
     * @throws Exception
     */
    private function send(Generated\Request $request, Duration $timeout): Generated\Response
    {
        for ($attempt = 1;; ++$attempt) {
            $discovery = $this->discovery ??= new Once($this->findCoordinator(...), retryOnCancel: true);
            $brokerId = null;

            try {
                $brokerId = $discovery->await();

                try {
                    $response = $this->cluster->request($request, timeout: $timeout, brokerId: $brokerId);
                } catch (Exception\UnknownBroker) {
                    // FindCoordinator may name a broker missing from our routing table.
                    $this->cluster->refreshMetadata();
                    $response = $this->cluster->request($request, timeout: $timeout, brokerId: $brokerId);
                }

                $errors = Errors::for($response);

                if (!$errors->has(...self::RETRIABLE)) {
                    // The coordinator is still the right one while it finishes a previous transaction.
                    if ($errors->has(ErrorCode::UnstableOffsetCommit) || (
                        ($this->transaction || $request instanceof Generated\TxnOffsetCommitRequest)
                        && !$errors->isEmpty
                        && array_all($errors->errors, static fn($error) => $error->code()->isRetriable())
                    )) {
                        delay(backoff($attempt));

                        continue;
                    }

                    return $response;
                }

                $reason = (string) $errors;
            } catch (NetworkException|Exception\UnknownBroker|Exception\ProtocolError $error) {
                if ($error instanceof Exception\ProtocolError && !$error->errors->has(...self::RETRIABLE)) {
                    throw $error;
                }

                $reason = $error->getMessage();
            }

            // Another caller may already have discovered a new coordinator.
            if ($this->discovery === $discovery) {
                $this->discovery = null;
                $this->logger->notice($this->transaction ? 'transaction coordinator invalidated' : 'group coordinator invalidated', [
                    'nodeId' => $brokerId,
                    'reason' => $reason,
                ]);
            }

            delay(backoff($attempt));
        }
    }

    /**
     * @return non-negative-int
     * @throws Exception
     */
    private function findCoordinator(): int
    {
        $response = $this->cluster->request(
            request: new Generated\FindCoordinatorRequest(
                key: $this->key,
                keyType: (int) $this->transaction,
                coordinatorKeys: [
                    $this->key,
                ],
            ),
            timeout: $this->requestTimeout,
        );

        $coordinator = $response->coordinators[0] ?? null;

        if ($coordinator !== null) {
            // Modern (v4+): per-entry node + error in the coordinators list.
            $brokerId = $coordinator->nodeId;
            $host = $coordinator->host;
            $port = $coordinator->port;
        } else {
            // Legacy (v3 and below): single coordinator at the top level.
            $brokerId = $response->nodeId;
            $host = $response->host;
            $port = $response->port;
        }

        $errors = Errors::for($response);

        if ($errors->isEmpty) {
            \assert($brokerId >= 0);

            // @infection-ignore-all
            $this->logger->info($this->transaction ? 'transaction coordinator discovered' : 'group coordinator discovered', [
                'nodeId' => $brokerId,
                'host' => $host,
                'port' => $port,
            ]);

            return $brokerId;
        }

        throw new Exception\ProtocolError($errors);
    }
}
