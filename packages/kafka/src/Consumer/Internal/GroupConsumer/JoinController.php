<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal\GroupConsumer;

use Thesis\Kafka\Consumer;
use Thesis\Kafka\Consumer\GroupMember;
use Thesis\Kafka\Consumer\RebalanceProtocol;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Internal\Coordinator;
use Thesis\Kafka\Internal\Protocol\DataSerializer;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Protocol\Errors;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\TopicPartition;
use function Thesis\Async\delay;
use function Thesis\Kafka\Internal\backoff;
use function Thesis\Kafka\Internal\nowNs;
use function Thesis\Time\toMs;
use function Thesis\Time\toNs;

/**
 * @internal
 */
final class JoinController
{
    private const string PROTOCOL_TYPE = 'consumer';

    public private(set) string $memberId = '';

    /**
     * @param non-empty-list<non-empty-string> $topics
     */
    public function __construct(
        private readonly Cluster $cluster,
        private readonly Coordinator $coordinator,
        private readonly Consumer\GroupConfig $group,
        private readonly array $topics,
        private readonly ContextLogger $logger,
        private readonly DataSerializer $data = new DataSerializer(),
    ) {}

    /**
     * @throws Exception
     */
    public function join(?Membership $previous): Membership
    {
        $deadline = nowNs() + toNs($this->group->sessionTimeout);

        for ($attempt = 1;; ++$attempt) {
            $join = $this->doJoin($previous);
            $errors = Errors::for($join);

            if ($errors->has(ErrorCode::MemberIDRequired)) {
                $this->memberId = $join->memberId;

                if ($attempt === 1) {
                    continue;
                }
            }

            if (!$errors->empty()) {
                $this->retry($errors, $attempt, $deadline);

                continue;
            }

            $this->memberId = $join->memberId;
            $memberId = $join->memberId;
            $isLeader = $join->leader === $memberId;
            $assignments = [];
            $subscriptions = [];

            if ($isLeader) {
                [$assignments, $subscriptions] = $this->balance($join);
            }

            $sync = $this->doSync($join, $memberId, $assignments);
            $errors = Errors::for($sync);

            if (!$errors->empty()) {
                $this->retry($errors, $attempt, $deadline);

                continue;
            }

            $this->cluster->watchedTopics = array_keys($subscriptions);

            // @infection-ignore-all
            $this->logger->info('joined group', [
                'generationId' => $join->generationId,
                'memberId' => $memberId,
                'protocol' => $sync->protocolName,
                'role' => $isLeader ? 'leader' : 'follower',
                'members' => $isLeader ? \count($join->members) : null,
            ]);

            return new Membership(
                memberId: $memberId,
                generationId: $join->generationId,
                protocolName: $sync->protocolName,
                assignments: $this->decodeAssignment($sync->assignment),
                subscriptions: $subscriptions,
            );
        }
    }

    /**
     * @param positive-int $attempt
     * @throws Exception\ProtocolError
     */
    private function retry(Errors $errors, int $attempt, int $deadline): void
    {
        if ($errors->has(ErrorCode::UnknownMemberID)) {
            $this->memberId = '';
        }

        if (nowNs() >= $deadline || !$errors->has(
            ErrorCode::UnknownMemberID,
            ErrorCode::MemberIDRequired,
            ErrorCode::RebalanceInProgress,
            ErrorCode::IllegalGeneration,
        )) {
            throw new Exception\ProtocolError($errors);
        }

        delay(backoff($attempt));
    }

    /**
     * @throws Exception
     */
    private function doJoin(?Membership $previous): Generated\JoinGroupResponse
    {
        $protocols = [];

        foreach ($this->group->balancers as $balancer) {
            $owned = [];

            if ($balancer->protocol() === RebalanceProtocol::Cooperative) {
                foreach ($previous->assignments ?? [] as $tp) {
                    $owned[$tp->topic][] = $tp->partition;
                }
            }

            $subscription = $balancer->memberMetadata($this->topics, $owned, $previous->generationId ?? -1);

            $protocols[] = new Generated\JoinGroupRequest\JoinGroupRequestProtocol(
                name: $balancer->name(),
                metadata: $this->data->serialize(
                    $subscription,
                    match ($balancer->protocol()) {
                        RebalanceProtocol::Eager => 0,
                        RebalanceProtocol::Cooperative => 1,
                    },
                ),
            );
        }

        $request = new Generated\JoinGroupRequest(
            groupId: $this->group->groupId,
            sessionTimeoutMs: toMs($this->group->sessionTimeout, \RoundingMode::HalfAwayFromZero),
            rebalanceTimeoutMs: toMs($this->group->rebalanceTimeout, \RoundingMode::HalfAwayFromZero),
            memberId: $this->memberId,
            groupInstanceId: $this->group->groupInstanceId,
            protocolType: self::PROTOCOL_TYPE,
            protocols: $protocols,
            reason: null,
        );

        // The coordinator holds a JoinGroup until every member has joined, up to the rebalance timeout.
        return $this->coordinator->request($request, hold: $this->group->rebalanceTimeout);
    }

    /**
     * @param list<Generated\SyncGroupRequest\SyncGroupRequestAssignment> $assignments
     * @throws Exception
     */
    private function doSync(
        Generated\JoinGroupResponse $joined,
        string $memberId,
        array $assignments,
    ): Generated\SyncGroupResponse {
        $request = new Generated\SyncGroupRequest(
            groupId: $this->group->groupId,
            generationId: $joined->generationId,
            memberId: $memberId,
            groupInstanceId: $this->group->groupInstanceId,
            protocolType: self::PROTOCOL_TYPE,
            protocolName: $joined->protocolName,
            assignments: $assignments,
        );

        // The coordinator holds the SyncGroup of a follower until the leader has sent
        // the assignment. The leader has the rebalance timeout for it.
        return $this->coordinator->request($request, hold: $this->group->rebalanceTimeout);
    }

    /**
     * @return array{
     *     list<Generated\SyncGroupRequest\SyncGroupRequestAssignment>,
     *     array<non-empty-string, ?Cluster\Metadata\TopicMetadata>
     * }
     * @throws Exception
     */
    private function balance(Generated\JoinGroupResponse $join): array
    {
        $balancer = $this->balancerFor($join->protocolName);

        $members = [];
        $subscribedTopics = [];

        foreach ($join->members as $member) {
            $subscription = $this->data->deserialize(Generated\ConsumerProtocolSubscription::class, $member->metadata);

            $ownedPartitions = [];

            foreach ($subscription->ownedPartitions as $tp) {
                $ownedPartitions[$tp->topic] = $tp->partitions;
            }

            $members[] = new GroupMember(
                memberId: $member->memberId,
                topics: $subscription->topics,
                ownedPartitions: $ownedPartitions,
                userData: $subscription->userData,
                groupInstanceId: $member->groupInstanceId,
            );

            array_push($subscribedTopics, ...$subscription->topics);
        }

        if ($subscribedTopics === []) {
            $subscribedTopics = $this->topics;
        }

        $metadata = $this->cluster->lookup($subscribedTopics, allowMissing: $this->cluster->watchedTopics !== []);
        $subscriptions = [];
        $partitionCounts = [];

        foreach ($subscribedTopics as $topic) {
            \assert($topic !== '');
            $subscriptions[$topic] = $metadata->topics[$topic] ?? null;
            $partitionCounts[$topic] = \count($metadata->topics[$topic]->partitions ?? []);
        }

        if ($join->skipAssignment) {
            return [[], $subscriptions];
        }

        \assert($members !== []);

        $planned = $balancer->assign($members, $partitionCounts);

        // @infection-ignore-all
        $this->logger->debug('computed assignment', [
            'balancer' => $balancer->name(),
            'plan' => array_map(
                static fn(array $partitions) => array_map(
                    \strval(...),
                    $partitions,
                ),
                $planned,
            ),
        ]);

        $version = match ($balancer->protocol()) {
            RebalanceProtocol::Eager => 0,
            RebalanceProtocol::Cooperative => 1,
        };

        $assignments = [];

        foreach ($planned as $memberId => $partitions) {
            $assignment = new Generated\ConsumerProtocolAssignment(
                assignedPartitions: self::groupByTopic($partitions),
                userData: null,
            );

            $assignments[] = new Generated\SyncGroupRequest\SyncGroupRequestAssignment(
                memberId: $memberId,
                assignment: $this->data->serialize($assignment, $version),
            );
        }

        return [$assignments, $subscriptions];
    }

    private function balancerFor(?string $protocolName): Consumer\ClassicGroupBalancer
    {
        foreach ($this->group->balancers as $balancer) {
            if ($balancer->name() === $protocolName) {
                return $balancer;
            }
        }

        throw new Exception\UnexpectedValue(
            "Coordinator selected unknown balancer protocol: '{$protocolName}'.",
        );
    }

    /**
     * @param list<TopicPartition> $partitions
     * @return list<Generated\ConsumerProtocolAssignment\TopicPartition>
     */
    private static function groupByTopic(array $partitions): array
    {
        $byTopic = [];

        foreach ($partitions as $tp) {
            $byTopic[$tp->topic][] = $tp->partition;
        }

        $result = [];

        foreach ($byTopic as $topic => $ids) {
            $result[] = new Generated\ConsumerProtocolAssignment\TopicPartition(
                topic: $topic,
                partitions: $ids,
            );
        }

        return $result;
    }

    /**
     * @return list<TopicPartition>
     */
    private function decodeAssignment(string $bytes): array
    {
        $assignment = $this->data->deserialize(Generated\ConsumerProtocolAssignment::class, $bytes);

        $result = [];

        foreach ($assignment->assignedPartitions as $tp) {
            $topic = $tp->topic;
            \assert($topic !== '');

            foreach ($tp->partitions as $partition) {
                \assert($partition >= 0);

                $result[] = new TopicPartition($topic, $partition);
            }
        }

        return $result;
    }
}
