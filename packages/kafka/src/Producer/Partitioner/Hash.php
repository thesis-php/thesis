<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Partitioner;

use Thesis\Kafka\Producer\Hasher;
use Thesis\Kafka\Producer\Partitioner;
use Thesis\Kafka\Producer\TopicPartitioner;

/**
 * @api
 */
final readonly class Hash implements Partitioner
{
    public function __construct(
        private Hasher $hasher = new Hasher\Murmur2(),
        private Partitioner $whenKeyIsNull = new RoundRobin(),
    ) {}

    #[\Override]
    public function forTopic(string $topic): TopicPartitioner
    {
        return new TopicPartitioner\Hash(
            $this->hasher,
            $this->whenKeyIsNull->forTopic($topic),
        );
    }
}
