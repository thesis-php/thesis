<?php

declare(strict_types=1);

namespace Thesis\Kafka\Exception;

use Thesis\Kafka\Exception;
use Thesis\Kafka\TopicPartition;

/**
 * The commit was rejected because the member does not own these partitions
 * in the current generation of the group. The member has lost them at a
 * rebalance, a rebalance runs now, or the member has not joined the group
 * yet. Nothing was committed. When the broker rejected the commit,
 * the previous exception is the {@see ProtocolError} with the errors of the
 * broker.
 *
 * @api
 */
final class CommitRejected extends Exception
{
    /**
     * @param non-empty-list<TopicPartition> $partitions
     */
    public function __construct(
        public readonly array $partitions,
        ?ProtocolError $previous = null,
    ) {
        $formatted = implode(', ', array_map(\strval(...), $partitions));

        parent::__construct("Commit of {$formatted} rejected: the member does not own these partitions in the current generation of the group.", previous: $previous);
    }
}
