<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal\GroupConsumer;

use Thesis\Async\Mutex;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Consumer\Internal\Delivery;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Internal\Coordinator;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Protocol\Errors;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\Protocol\Generated\OffsetCommitRequest\OffsetCommitRequestTopic;
use Thesis\Kafka\TopicPartition;

/**
 * Keeps two positions per owned partition and commits them. The delivered
 * position is behind the last batch that was given to the user. The processed
 * position is behind the last batch that the user has finished.
 *
 * Commits run one after another, in the order of the calls. So a commit that started later never reaches
 * the coordinator before an earlier one, and a committed position is not replaced by a lower one.
 * A commit that is cancelled while it waits for its turn lets the next one wait for the previous one.
 *
 * @internal
 */
final class OffsetCommitter
{
    /**
     * The membership of the current generation. Commits carry its member id and generation.
     */
    private ?Membership $membership = null;

    /**
     * The local assignment in which we acquired each partition. Keep it across
     * rebalances until the partition leaves the assignment.
     *
     * @var TopicPartition\Map<int>
     */
    private TopicPartition\Map $owned;

    private int $assignment = 0;

    /**
     * @var ?\WeakReference<TransactionOffsets>
     */
    private ?\WeakReference $transaction = null;

    /**
     * The delivery generation must match for transactions. Ordinary commits only require continuous ownership.
     *
     * @var \WeakMap<Consumer\Record, int>
     */
    private readonly \WeakMap $ownership;

    /**
     * @var TopicPartition\Map<EpochOffset>
     */
    private readonly TopicPartition\Map $delivered;

    /**
     * @var TopicPartition\Map<EpochOffset>
     */
    private readonly TopicPartition\Map $processed;

    /**
     * Per owned partition: the offset that this member has committed last.
     *
     * @var TopicPartition\Map<int>
     */
    private TopicPartition\Map $committed;

    /**
     * Held by the commit that runs now. Its waiters get it in the order of their calls.
     */
    private readonly Mutex $turn;

    public function __construct(
        private readonly Cluster $cluster,
        private readonly Coordinator $coordinator,
        private readonly Consumer\GroupConfig $group,
    ) {
        $this->owned = new TopicPartition\Map();
        $this->ownership = new \WeakMap();
        $this->delivered = new TopicPartition\Map();
        $this->processed = new TopicPartition\Map();
        $this->committed = new TopicPartition\Map();
        $this->turn = new Mutex();
    }

    /**
     * Starts a new generation. The positions of the lost partitions are
     * forgotten: another member owns them now and commits them itself.
     */
    public function assign(Membership $membership): void
    {
        ++$this->assignment;

        /** @var TopicPartition\Map<int> */
        $owned = new TopicPartition\Map();

        foreach ($membership->assignments as $tp) {
            $owned[$tp] = $this->owned[$tp] ?? $this->assignment;
        }

        $this->membership = $membership;
        $this->owned = $owned;

        foreach ([$this->delivered, $this->processed, $this->committed] as $positions) {
            $lost = [];

            foreach ($positions as $tp) {
                if (!isset($owned[$tp])) {
                    $lost[] = $tp;
                }
            }

            foreach ($lost as $tp) {
                unset($positions[$tp]);
            }
        }
    }

    /**
     * The batch is given to the user now. It is a batch of the current generation.
     *
     * @param non-empty-list<Consumer\Record> $batch
     */
    public function delivered(array $batch): void
    {
        foreach ($batch as $record) {
            $tp = $record->toTopicPartition();
            $this->ownership[$record] = $this->assignment;
            self::advance($this->delivered, $tp, new EpochOffset($record->leaderEpoch, $record->offset + 1));
        }
    }

    /**
     * @throws Exception
     */
    public function transaction(GroupSession $session, Membership $membership): TransactionOffsets
    {
        if ($this->turn->isLocked || $this->transaction?->get() !== null) {
            throw new Exception\InvalidTransactionState('This consumer already has a commit in progress.');
        }

        $offsets = new TransactionOffsets($session, $membership, $this->group, $this->coordinator, $this);
        $this->transaction = \WeakReference::create($offsets);

        return $offsets;
    }

    /**
     * @param non-empty-list<Consumer\Record> $records
     * @param TopicPartition\Map<EpochOffset> $pending
     * @throws Exception\CommitRejected
     */
    public function stage(array $records, TopicPartition\Map $pending): void
    {
        foreach ($records as $record) {
            if (($this->ownership[$record] ?? null) !== $this->assignment) {
                throw new Exception\CommitRejected([$record->toTopicPartition()]);
            }

            $tp = $record->toTopicPartition();
            self::advance($pending, $tp, new EpochOffset($record->leaderEpoch, $record->offset + 1));
        }
    }

    /**
     * @param TopicPartition\Map<EpochOffset> $pending
     */
    public function finishTransaction(Membership $membership, TopicPartition\Map $pending, bool $commit): void
    {
        $this->transaction = null;

        if ($commit && $this->membership === $membership) {
            foreach ($pending->iterate() as $tp => $position) {
                $this->committed[$tp] = $position->offset;
            }
        }
    }

    public function forgetDelivery(TopicPartition $partition): void
    {
        unset($this->delivered[$partition], $this->processed[$partition]);
    }

    /**
     * The user has finished the batch.
     */
    public function processed(Delivery $delivery): void
    {
        // A seek or a rebalance during processing invalidates the batch.
        if (!$delivery->cursor->isCurrent) {
            return;
        }

        foreach (self::offsets($delivery->batch)->iterate() as $tp => $offset) {
            self::advance($this->processed, $tp, $offset);
        }
    }

    /**
     * Commit exactly the given records: for each {@see TopicPartition} the highest
     * record offset + 1, i.e. the next offset to read.
     *
     * @param non-empty-list<Consumer\Record> $records
     * @throws Exception\CommitRejected
     * @throws Exception
     */
    public function commitRecords(array $records): void
    {
        $this->commit(function () use ($records): TopicPartition\Map {
            $lost = [];

            // Check every record after waiting for the commit lock. A newer
            // record of the same partition must not hide a stale one.
            foreach ($records as $record) {
                $tp = $record->toTopicPartition();
                $owner = $this->owned[$tp] ?? null;

                if ($owner === null || ($this->ownership[$record] ?? $owner) < $owner) {
                    $lost[$tp->toKey()] = $tp;
                }
            }

            if ($lost !== []) {
                throw new Exception\CommitRejected(array_values($lost));
            }

            return self::offsets($records);
        });
    }

    /**
     * Commit the delivered position of every owned partition that has not been committed yet.
     *
     * @throws Exception\CommitRejected
     * @throws Exception
     */
    public function commitDelivered(): void
    {
        $this->commit(fn() => $this->uncommitted($this->delivered));
    }

    /**
     * Commit the processed position of every owned partition that has not been committed yet.
     *
     * @throws Exception\CommitRejected
     * @throws Exception
     */
    public function commitProcessed(): void
    {
        $this->commit(fn() => $this->uncommitted($this->processed));
    }

    /**
     * @param \Closure(): TopicPartition\Map<EpochOffset> $select gives the offsets when the commit can start
     * @throws Exception
     */
    private function commit(\Closure $select): void
    {
        if ($this->transaction?->get() !== null) {
            throw new Exception\InvalidTransactionState('This consumer has offsets in an open transaction.');
        }

        $this->turn->synchronized(fn() => $this->send($select()));
    }

    /**
     * @param TopicPartition\Map<EpochOffset> $offsets
     * @throws Exception
     */
    private function send(TopicPartition\Map $offsets): void
    {
        $partitions = [];

        foreach ($offsets as $tp) {
            $partitions[] = $tp;
        }

        $membership = $this->membership;

        if ($membership === null || $partitions === []) {
            return;
        }

        /** @var array<int|non-empty-string, list<OffsetCommitRequestTopic\OffsetCommitRequestPartition>> */
        $byTopic = [];

        foreach ($partitions as $tp) {
            $byTopic[$tp->topic][] = new OffsetCommitRequestTopic\OffsetCommitRequestPartition(
                partitionIndex: $tp->partition,
                committedOffset: $offsets[$tp]->offset,
                committedLeaderEpoch: $offsets[$tp]->epoch,
                committedMetadata: null,
            );
        }

        $topics = [];

        foreach ($byTopic as $topic => $topicPartitions) {
            $topic = (string) $topic;
            $topics[] = new OffsetCommitRequestTopic(
                name: $topic,
                topicId: $this->cluster->topic($topic)->topicId,
                partitions: $topicPartitions,
            );
        }

        // A metadata lookup can suspend while the group rebalances.
        if ($membership !== $this->membership) {
            throw new Exception\CommitRejected($partitions);
        }

        $response = $this->coordinator->request(
            new Generated\OffsetCommitRequest(
                groupId: $this->group->groupId,
                generationIdOrMemberEpoch: $membership->generationId,
                memberId: $membership->memberId,
                groupInstanceId: $this->group->groupInstanceId,
                retentionTimeMs: -1, // broker default
                topics: $topics,
            ),
        );

        $errors = Errors::for($response);

        if (!$errors->isEmpty) {
            // The generation of the member is not the current one: a rebalance has started or ended.
            if ($errors->has(
                ErrorCode::RebalanceInProgress,
                ErrorCode::IllegalGeneration,
                ErrorCode::UnknownMemberID,
            )) {
                throw new Exception\CommitRejected($partitions, new Exception\ProtocolError($errors));
            }

            throw new Exception\ProtocolError($errors);
        }

        foreach ($partitions as $tp) {
            // A partition lost while the request ran is not ours to track.
            if (isset($this->owned[$tp])) {
                $this->committed[$tp] = $offsets[$tp]->offset;
            }
        }
    }

    /**
     * @param TopicPartition\Map<EpochOffset> $positions
     * @return TopicPartition\Map<EpochOffset>
     */
    private function uncommitted(TopicPartition\Map $positions): TopicPartition\Map
    {
        /** @var TopicPartition\Map<EpochOffset> */
        $offsets = new TopicPartition\Map();

        foreach ($positions as $tp) {
            if ($positions[$tp]->offset > ($this->committed[$tp] ?? -1)) {
                $offsets[$tp] = $positions[$tp];
            }
        }

        return $offsets;
    }

    /**
     * @param TopicPartition\Map<EpochOffset> $positions
     */
    private static function advance(TopicPartition\Map $positions, TopicPartition $tp, EpochOffset $offset): void
    {
        $current = $positions[$tp] ?? null;

        if ($current === null || $offset->offset > $current->offset) {
            $positions[$tp] = $offset;
        }
    }

    /**
     * @param non-empty-list<Consumer\Record> $records
     * @return TopicPartition\Map<EpochOffset>
     */
    private static function offsets(array $records): TopicPartition\Map
    {
        /** @var TopicPartition\Map<EpochOffset> */
        $offsets = new TopicPartition\Map();

        foreach ($records as $record) {
            // Keep the highest offset per partition, with the epoch of that
            // record. The broker fences the commit against this epoch.
            $tp = $record->toTopicPartition();
            self::advance($offsets, $tp, new EpochOffset($record->leaderEpoch, $record->offset + 1));
        }

        return $offsets;
    }
}
