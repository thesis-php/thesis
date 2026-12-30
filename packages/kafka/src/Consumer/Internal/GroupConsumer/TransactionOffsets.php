<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal\GroupConsumer;

use Thesis\Kafka\Consumer;
use Thesis\Kafka\Consumer\Internal\GroupConsumer;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Internal\Coordinator;
use Thesis\Kafka\Producer\Internal\TransactionManager;
use Thesis\Kafka\Protocol\Generated\TxnOffsetCommitRequest;
use Thesis\Kafka\Protocol\Generated\TxnOffsetCommitRequest\TxnOffsetCommitRequestTopic;
use Thesis\Kafka\TopicPartition;

/**
 * @internal
 */
final readonly class TransactionOffsets
{
    /**
     * @var TopicPartition\Map<EpochOffset>
     */
    private TopicPartition\Map $pending;

    public function __construct(
        private GroupSession $session,
        private Membership $membership,
        private Consumer\GroupConfig $group,
        private Coordinator $coordinator,
        private OffsetCommitter $committer,
    ) {
        $this->pending = new TopicPartition\Map();
    }

    /**
     * @param non-empty-list<Consumer\Record> $records
     * @throws Exception
     */
    public function send(TransactionManager $manager, GroupConsumer $consumer, array $records): void
    {
        $this->committer->stage($records, $this->pending);
        $this->check($consumer);
        /** @var array<int|non-empty-string, list<TxnOffsetCommitRequestTopic\TxnOffsetCommitRequestPartition>> */
        $byTopic = [];

        foreach ($this->pending->iterate() as $tp => $offset) {
            $byTopic[$tp->topic][] = new TxnOffsetCommitRequestTopic\TxnOffsetCommitRequestPartition(
                $tp->partition,
                $offset->offset,
                $offset->epoch,
                null,
            );
        }

        $topics = [];

        foreach ($byTopic as $name => $partitions) {
            $topics[] = new TxnOffsetCommitRequestTopic((string) $name, $partitions);
        }

        $identity = $manager->identity();
        $manager->offsets(new TxnOffsetCommitRequest(
            $manager->id,
            $this->group->groupId,
            $identity->producerId,
            $identity->producerEpoch,
            $this->membership->generationId,
            $this->membership->memberId,
            $this->group->groupInstanceId,
            $topics,
        ), $this->coordinator);
        $this->check($consumer);
    }

    /**
     * A rebalance may have started while output was draining, before the next periodic heartbeat.
     *
     * @throws Exception
     */
    public function confirm(GroupConsumer $consumer): void
    {
        $this->check($consumer);
        $errors = $this->session->sendHeartbeat();

        if (!$errors->isEmpty) {
            throw new Exception\ProtocolError($errors);
        }

        $this->check($consumer);
    }

    /**
     * @throws Exception\CommitRejected
     */
    private function check(GroupConsumer $consumer): void
    {
        if ($consumer->liveSession() !== $this->session) {
            foreach ($this->pending as $tp) {
                throw new Exception\CommitRejected([$tp]);
            }
        }
    }

    public function finish(bool $commit): void
    {
        $this->committer->finishTransaction($this->membership, $this->pending, $commit);
    }
}
