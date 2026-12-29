<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Thesis\Async\Cancelled;

/**
 * @api
 */
interface ConsumerSession extends ConsumerContext
{
    /**
     * Reads this partition from $offset on the next delivery. Discards its prefetched batches.
     * A group member can seek only within its current assignment. This does not commit an offset.
     *
     * @param non-negative-int $offset
     * @throws Exception\UnknownPartition if the consumer does not own the partition
     * @throws Exception\ConsumerClosed if the consumer is closed
     * @throws Exception if a direct consumer cannot resolve the partition
     * @throws Cancelled if cancelled during lookup
     */
    public function seek(TopicPartition $partition, int $offset): void;

    /**
     * Looks up the first record at or after $timestamp without moving the consumer.
     *
     * @return ?non-negative-int null when no such record exists
     * @throws Exception\InvalidConfiguration for a time outside Kafka's timestamp range
     * @throws Exception\ConsumerClosed if the consumer is closed
     * @throws Exception if the metadata or offset request fails
     * @throws Cancelled if cancelled during lookup
     */
    public function offsetForTime(TopicPartition $partition, \DateTimeImmutable $timestamp): ?int;

    /**
     * Commits the progress to the group coordinator. For each partition of the records, the committed offset
     * is the highest offset of its records + 1: the next offset to read.
     *
     * Offsets are linear, so a commit says that every record up to that offset was processed. Process
     * the whole prefix, not a sparse subset, or the gaps count as done.
     *
     * The member must own each partition now. Records this consumer delivered before losing a partition
     * remain invalid after it gets the partition back. Either violation rejects the whole call before
     * sending a request. Before the first join the member owns nothing. A failed commit does not
     * close the consumer. Commits run one after another, in the order of the calls.
     *
     * Only for a member of a group: a consumer without a group commits nothing.
     *
     * @param Consumer\Record|non-empty-list<Consumer\Record> $records
     * @throws Exception\CommitRejected if ownership was lost, is missing or the group rejected the commit at a rebalance
     * @throws Exception\ConsumerClosed if the consumer is closed, also by a {@see close()} during the commit
     * @throws Exception\RequestTimedOut if the coordinator did not answer in time
     * @throws Exception
     */
    public function commitRecords(Consumer\Record|array $records): void;

    /**
     * Commits the delivered position of every partition that the member owns now: the position behind
     * the last batch that the consumer has given you. A call inside the loop body commits the current batch too.
     *
     * Unlike {@see commitRecords()}, it takes nothing: the consumer tracks how far it has delivered
     * each partition, so you need not keep the records. It is also the cheaper call: instead of a commit
     * per batch, call it from time to time, and one commit covers many batches. Offsets that are already
     * committed are skipped, so a call when nothing new has arrived, or before the first join, sends nothing.
     *
     * A failed commit does not close the consumer. The positions stay, so a later call can send them.
     *
     * Only for a member of a group: a consumer without a group commits nothing.
     *
     * @throws Exception\CommitRejected if the group rejected the commit at a rebalance
     * @throws Exception\ConsumerClosed if the consumer is closed, also by a {@see close()} during the commit
     * @throws Exception\RequestTimedOut if the coordinator did not answer in time
     * @throws Exception
     */
    public function commitUncommitted(): void;
}
