<?php

declare(strict_types=1);

namespace Thesis\Kafka\Partitioner;

use Testo\Assert;
use Testo\Test;
use Thesis\Kafka\Producer\Partitioner;
use Thesis\Kafka\Producer\Record;
use Thesis\Kafka\Producer\TopicPartitioner;

final class HashTopicPartitionerTest
{
    #[Test]
    public function hashesNonNullKeyLikeKafkaPartitioner(): void
    {
        $partitioner = new Partitioner\Hash()->forTopic('x');

        Assert::same(
            $partitioner->partition(new Record(value: null, key: '21'), 7),
            3,
        );
    }

    #[Test]
    public function fallsBackWhenKeyIsNull(): void
    {
        $partitioner = new Partitioner\Hash()->forTopic('x');

        Assert::same(
            $partitioner->partition(new Record(value: null), 3),
            0,
        );
    }

    #[Test]
    public function forwardsRotateToStickyFallbackForNullKeyFlow(): void
    {
        /** @var TopicPartitioner\Hash */
        $partitioner = new Partitioner\Hash()->forTopic('x');

        Assert::same($partitioner->partition(new Record(value: null), 3), 0);

        $partitioner->rotate(0, 3);

        Assert::same($partitioner->partition(new Record(value: null), 3), 1);
    }

    #[Test]
    public function rotateDoesNotAffectPartitionChosenForKeyedRecords(): void
    {
        /** @var TopicPartitioner\Hash */
        $partitioner = new Partitioner\Hash()->forTopic('x');

        $record = new Record(value: null, key: '21');

        Assert::same($partitioner->partition($record, 7), 3);

        $partitioner->rotate(0, 7);

        Assert::same($partitioner->partition($record, 7), 3);
    }
}
