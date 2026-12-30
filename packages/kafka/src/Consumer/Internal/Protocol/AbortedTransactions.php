<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal\Protocol;

use Thesis\Kafka\Internal\Protocol\Record;
use Thesis\Kafka\Protocol\Generated\FetchResponse\FetchableTopicResponse\PartitionData\AbortedTransaction;
use Thesis\Kafka\Protocol\Reader;

/**
 * The abort index of one partition in one Fetch response. It includes transactions that began
 * before the requested offset. The broker can list them in a different order from their first offsets.
 *
 * @internal
 */
final class AbortedTransactions
{
    /**
     * @var array<int, true>
     */
    private array $active = [];

    /**
     * @param list<AbortedTransaction> $pending
     */
    public function __construct(
        private array $pending,
    ) {
        usort($this->pending, static fn($a, $b) => $b->firstOffset <=> $a->firstOffset);
    }

    public function contains(Records $batch, Reader $reader, int $recordCount): bool
    {
        while (($next = array_last($this->pending)) !== null && $next->firstOffset < $batch->nextOffset) {
            $this->active[$next->producerId] = true;
            array_pop($this->pending);
        }

        if (!isset($this->active[$batch->producerId]) || !$batch->attributes->isTransactional) {
            return false;
        }

        if ($batch->attributes->isControlBatch && $recordCount > 0) {
            // Control keys start with an int16 version and an int16 type. Type zero ends an abort.
            $key = Record::decode($reader)->key;

            if ($key !== null && substr($key, 2, 2) === "\0\0") {
                unset($this->active[$batch->producerId]);
            }
        }

        return true;
    }
}
