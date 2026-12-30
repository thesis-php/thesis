<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal;

use Thesis\Kafka\Exception;
use Thesis\Kafka\Internal\Cluster\Metadata;

/**
 * @internal
 */
interface MetadataProvider
{
    /**
     * Returns the metadata of a topic: its partitions, their leaders and replicas. The implementation decides
     * whether the cache answers or a broker is asked. Concurrent calls for one topic share one request.
     *
     * @param non-empty-string $topic
     * @throws Exception\UnknownTopic if the broker reports no such topic
     * @throws Exception\RequestTimedOut if the broker does not answer in time
     * @throws Exception
     */
    public function topic(string $topic): Metadata\TopicMetadata;
}
