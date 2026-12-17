<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\GroupBalancer;

use Testo\Assert;
use Testo\Test;
use Thesis\Kafka\Consumer\GroupMember;
use Thesis\Kafka\TopicPartition;

final readonly class RangeGroupBalancerTest
{
    #[Test]
    public function staticMembersComeFirstInInstanceOrder(): void
    {
        $assigned = new RangeGroupBalancer()->assign(
            members: [
                new GroupMember('A', ['orders']),
                new GroupMember('B', ['orders'], groupInstanceId: 'worker-2'),
                new GroupMember('C', ['orders'], groupInstanceId: 'worker-1'),
            ],
            partitionCounts: ['orders' => 3],
        );

        Assert::same($assigned['C'][0]->partition ?? null, 0);
        Assert::same($assigned['B'][0]->partition ?? null, 1);
        Assert::same($assigned['A'][0]->partition ?? null, 2);
    }

    #[Test]
    public function splitsOneTopicIntoContiguousRanges(): void
    {
        $balancer = new RangeGroupBalancer();

        $assigned = $balancer->assign(
            members: [
                new GroupMember('A', ['orders']),
                new GroupMember('B', ['orders']),
            ],
            partitionCounts: ['orders' => 6],
        );

        Assert::equals(
            $assigned['A'] ?? null,
            [
                new TopicPartition('orders', 0),
                new TopicPartition('orders', 1),
                new TopicPartition('orders', 2),
            ],
        );
        Assert::equals(
            $assigned['B'] ?? null,
            [
                new TopicPartition('orders', 3),
                new TopicPartition('orders', 4),
                new TopicPartition('orders', 5),
            ],
        );
    }

    #[Test]
    public function givesLeftoverToEarlierSubscribers(): void
    {
        $balancer = new RangeGroupBalancer();

        $assigned = $balancer->assign(
            members: [
                new GroupMember('A', ['orders']),
                new GroupMember('B', ['orders']),
            ],
            partitionCounts: ['orders' => 7],
        );

        Assert::equals(
            $assigned['A'] ?? null,
            [
                new TopicPartition('orders', 0),
                new TopicPartition('orders', 1),
                new TopicPartition('orders', 2),
                new TopicPartition('orders', 3),
            ],
        );
        Assert::equals(
            $assigned['B'] ?? null,
            [
                new TopicPartition('orders', 4),
                new TopicPartition('orders', 5),
                new TopicPartition('orders', 6),
            ],
        );
    }

    #[Test]
    public function coPartitionsAcrossTopics(): void
    {
        $balancer = new RangeGroupBalancer();

        $assigned = $balancer->assign(
            members: [
                new GroupMember('A', ['orders', 'payments']),
                new GroupMember('B', ['orders', 'payments']),
            ],
            partitionCounts: ['orders' => 3, 'payments' => 3],
        );

        Assert::equals(
            $assigned['A'] ?? null,
            [
                new TopicPartition('orders', 0),
                new TopicPartition('orders', 1),
                new TopicPartition('payments', 0),
                new TopicPartition('payments', 1),
            ],
        );
        Assert::equals(
            $assigned['B'] ?? null,
            [
                new TopicPartition('orders', 2),
                new TopicPartition('payments', 2),
            ],
        );
    }
}
