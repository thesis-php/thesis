<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal;

use Thesis\Kafka\Protocol\Generated;

/**
 * Brokers can support the new RPC versions before the cluster enables KIP-890.
 * Keep one decision across the coordinator and all partition leaders, including reconnects.
 *
 * @internal
 */
final class TransactionProtocol
{
    private ?bool $enabled = null;

    public bool $isV2Enabled {
        get => $this->enabled === true;
    }

    /**
     * @param list<Generated\ApiVersionsResponse\FinalizedFeatureKey> $features
     */
    public function negotiate(array $features): void
    {
        $this->enabled ??= array_any(
            $features,
            static fn($feature) => $feature->name === 'transaction.version' && $feature->maxVersionLevel >= 2,
        );
    }

    /**
     * @param non-negative-int $version
     * @param Generated\Request<*> $request
     * @return non-negative-int
     */
    public function version(Generated\Request $request, int $version): int
    {
        if ($this->isV2Enabled) {
            return $version;
        }

        return match (true) {
            $request instanceof Generated\ProduceRequest && $request->transactionalId !== null => min(11, $version),
            $request instanceof Generated\EndTxnRequest, $request instanceof Generated\TxnOffsetCommitRequest => min(4, $version),
            default => $version,
        };
    }
}
