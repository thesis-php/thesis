<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal;

use Thesis\Async\Group;
use Thesis\Kafka\Config;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Internal\Coordinator;

/**
 * @internal
 */
final readonly class GroupConsumerFactory
{
    public function __construct(
        private Config $config,
        private ContextLogger $logger,
    ) {}

    /**
     * @param Group $clientGroup the group of the client: it runs the background work of the consumer
     * @param non-empty-list<non-empty-string> $topics
     */
    public function create(
        Group $clientGroup,
        array $topics,
        Consumer\Config $config,
        Consumer\GroupConfig $group,
    ): GroupConsumer {
        $cluster = new Cluster($clientGroup, $this->config, $this->logger);

        // @infection-ignore-all
        $logger = $this->logger->with([
            'component' => 'group-consumer',
            'topics' => implode(', ', $topics),
            'autoOffsetReset' => $config->autoOffsetReset->name,
            'isolationLevel' => $config->isolationLevel->name,
            'groupId' => $group->groupId,
            'groupInstanceId' => $group->groupInstanceId,
            'autocommit' => $group->autocommit,
            'balancers' => array_map(
                static fn(Consumer\GroupBalancer $balancer) => $balancer->name(),
                $group->balancers,
            ),
        ]);

        $coordinator = new Coordinator(
            key: $group->groupId,
            cluster: $cluster,
            logger: $logger,
            requestTimeout: $this->config->requestTimeout,
            sessionTimeout: $group->sessionTimeout,
        );

        $lister = new OffsetLister(
            cluster: $cluster,
            config: $config,
            requestTimeout: $this->config->requestTimeout,
            logger: $logger,
        );

        $consumer = new AssignmentConsumer(
            group: $clientGroup,
            cluster: $cluster,
            config: $config,
            offsets: $lister,
            requestTimeout: $this->config->requestTimeout,
            logger: $logger,
        );

        $joinController = new GroupConsumer\JoinController(
            cluster: $cluster,
            coordinator: $coordinator,
            group: $group,
            topics: $topics,
            logger: $logger,
        );

        $offsets = new GroupConsumer\OffsetResolver(
            cluster: $cluster,
            coordinator: $coordinator,
            lister: $lister,
            groupId: $group->groupId,
            autoOffsetReset: $config->autoOffsetReset,
            logger: $logger,
            requireStable: $config->isolationLevel === Consumer\IsolationLevel::ReadCommitted,
        );

        $committer = new GroupConsumer\OffsetCommitter(
            cluster: $cluster,
            coordinator: $coordinator,
            group: $group,
        );

        return new GroupConsumer(
            clientGroup: $clientGroup,
            cluster: $cluster,
            requestTimeout: $this->config->requestTimeout,
            logger: $logger,
            consumer: $consumer,
            config: $config,
            group: $group,
            coordinator: $coordinator,
            joinController: $joinController,
            offsets: $offsets,
            committer: $committer,
        );
    }
}
