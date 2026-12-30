<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal\GroupConsumer;

use Thesis\Kafka\Internal\Cluster\Metadata;
use Thesis\Kafka\TopicPartition;

/**
 * @internal
 */
final readonly class Membership
{
    /**
     * @param string $memberId the id the coordinator assigned this member;
     *        stable for the generation, reused as input to the next join
     * @param int $generationId The generation this membership belongs to.
     *        Heartbeats and commits carrying a stale generation are rejected.
     * @param list<TopicPartition> $assignments
     * @param array<non-empty-string, ?Metadata\TopicMetadata> $subscriptions leader only, null for a missing topic
     */
    public function __construct(
        public string $memberId,
        public int $generationId,
        public ?string $protocolName,
        public array $assignments,
        public array $subscriptions,
    ) {}

    public function needsRebalance(Metadata $metadata): bool
    {
        foreach ($this->subscriptions as $topic => $before) {
            $after = $metadata->topics[$topic] ?? null;

            if (\count($before->partitions ?? []) !== \count($after->partitions ?? [])) {
                return true;
            }

            // A topic can be deleted and recreated between two refreshes.
            if ($before !== null && $after !== null && !$before->topicId->equals($after->topicId)) {
                return true;
            }
        }

        return false;
    }
}
