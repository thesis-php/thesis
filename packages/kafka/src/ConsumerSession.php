<?php

declare(strict_types=1);

namespace Thesis\Kafka;

/**
 * @api
 */
interface ConsumerSession extends ConsumerContext
{
    /**
     * Commits the progress to the group coordinator. For each partition of the records, the committed offset
     * is the highest offset of its records + 1: the next offset to read.
     *
     * Offsets are linear, so a commit says that every record up to that offset was processed. Process
     * the whole prefix, not a sparse subset, or the gaps count as done.
     *
     * Every record must belong to a partition that the member owns now. Otherwise nothing is committed
     * and no request is sent. Before the first join the member owns nothing. A failed commit does not
     * close the consumer. Commits run one after another, in the order of the calls.
     *
     * Only for a member of a group: a consumer without a group commits nothing.
     *
     * @param Consumer\Record|non-empty-list<Consumer\Record> $records
     * @throws Exception\CommitRejected if the member does not own a partition now, or the group rejected the commit at a rebalance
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
