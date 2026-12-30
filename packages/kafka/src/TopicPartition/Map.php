<?php

declare(strict_types=1);

namespace Thesis\Kafka\TopicPartition;

use Thesis\Kafka\TopicPartition;

/**
 * An SplObjectStorage that hashes a TopicPartition by its topic and partition instead of the object identity:
 * a lookup with a new TopicPartition finds the entry stored under an equal one.
 *
 * @template TValue
 * @template-extends \SplObjectStorage<TopicPartition, TValue>
 *
 * @api
 */
final class Map extends \SplObjectStorage
{
    public function getHash(object $object): string
    {
        return $object->toKey();
    }

    /**
     * Lists the topic of each entry, once per partition.
     *
     * @return list<non-empty-string>
     */
    public function topics(): array
    {
        $topics = [];

        foreach ($this as $key) {
            $topics[] = $key->topic;
        }

        return $topics;
    }

    /**
     * @return \Generator<TopicPartition, TValue>
     */
    public function iterate(): \Generator
    {
        foreach ($this as $key) {
            yield $key => $this[$key];
        }
    }

    /**
     * @return iterable<array-key, TValue>
     */
    public function values(): iterable
    {
        foreach ($this as $key) {
            yield $this[$key];
        }
    }
}
