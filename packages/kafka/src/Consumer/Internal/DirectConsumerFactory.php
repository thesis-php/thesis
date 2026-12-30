<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal;

use Thesis\Async\Group;
use Thesis\Kafka\Config;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Internal\Cluster;
use Thesis\Kafka\Internal\ContextLogger;

/**
 * @internal
 */
final readonly class DirectConsumerFactory
{
    public function __construct(
        private Config $config,
        private ContextLogger $logger,
    ) {}

    /**
     * @param Group $group the group of the client: it runs the background work of the consumer
     * @param non-empty-list<non-empty-string> $topics
     * @param array<string, Consumer\Partition> $selection
     */
    public function create(
        Group $group,
        array $topics,
        Consumer\Config $config,
        array $selection = [],
    ): DirectConsumer {
        $cluster = new Cluster($group, $this->config, $this->logger);

        // @infection-ignore-all
        $logger = $this->logger->with([
            'component' => 'direct-consumer',
            'topics' => implode(', ', $topics),
            'autoOffsetReset' => $config->autoOffsetReset->name,
            'isolationLevel' => $config->isolationLevel->name,
        ]);

        $offsets = new OffsetLister(
            cluster: $cluster,
            config: $config,
            requestTimeout: $this->config->requestTimeout,
            logger: $logger,
        );

        $consumer = new AssignmentConsumer(
            group: $group,
            cluster: $cluster,
            config: $config,
            offsets: $offsets,
            requestTimeout: $this->config->requestTimeout,
            logger: $logger,
        );

        $buffer = new Buffer($config->prefetchBufferSize, $config->pollTimeout);

        return new DirectConsumer(
            group: $group,
            cluster: $cluster,
            consumer: $consumer,
            offsets: $offsets,
            topics: $topics,
            selection: $selection,
            logger: $logger,
            buffer: $buffer,
        );
    }
}
