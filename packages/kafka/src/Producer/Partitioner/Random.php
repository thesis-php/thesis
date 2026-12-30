<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Partitioner;

use Random\Randomizer;
use Thesis\Kafka\Producer\Partitioner;
use Thesis\Kafka\Producer\TopicPartitioner;

/**
 * @api
 */
final readonly class Random implements Partitioner
{
    public function __construct(
        private Randomizer $randomizer = new Randomizer(),
    ) {}

    #[\Override]
    public function forTopic(string $topic): TopicPartitioner
    {
        return new TopicPartitioner\Random($this->randomizer);
    }
}
