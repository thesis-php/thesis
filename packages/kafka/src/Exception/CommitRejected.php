<?php

declare(strict_types=1);

namespace Thesis\Kafka\Exception;

use Thesis\Kafka\Exception;
use Thesis\Kafka\TopicPartition;

/**
 * The member does not own these partitions, lost them since delivery,
 * or tried to commit during a rebalance. Nothing was committed.
 * When the broker rejected the commit,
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

        parent::__construct("Commit of {$formatted} rejected: missing or lost partition ownership, or a rebalance in progress.", previous: $previous);
    }
}
