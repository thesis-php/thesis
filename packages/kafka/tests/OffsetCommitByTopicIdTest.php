<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Test;
use Thesis\Kafka\Consumer\Internal\GroupConsumer\Coordinator;
use Thesis\Kafka\Consumer\Internal\GroupConsumer\Membership;
use Thesis\Kafka\Consumer\Internal\GroupConsumer\OffsetCommitter;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Protocol\Generated\ApiKey;
use Thesis\Kafka\Testing\Kafka;
use function Thesis\Time\sec;

final readonly class OffsetCommitByTopicIdTest
{
    #[Test]
    public function commitLooksUpMissingTopicId(): void
    {
        Kafka::connect(...Kafka::KAFKA_4_SEEDS)->test(static function (Kafka $kafka): void {
            Assert::int($kafka->negotiatedVersion(ApiKey::OffsetCommit) ?? -1)->greaterThanOrEqual(10);
            $topic = $kafka->topic();
            $kafka->producer()->produceSync(new Producer\Record('value', topic: $topic));
            $consumer = $kafka->groupConsumer($topic);
            $records = $kafka->consume($consumer, count: 1);
            \assert($records !== []);

            // A standalone commit uses generation -1. Start with a separate, cold metadata cache.
            $groupId = $kafka->groupId();
            $cluster = $kafka->cluster();
            Assert::false(isset($cluster->metadata()->topics[$topic]));
            $coordinator = new Coordinator($groupId, $cluster, ContextLogger::null(), sec(5), sec(6));
            $committer = new OffsetCommitter($cluster, $coordinator, new Consumer\GroupConfig($groupId));
            $committer->assign(new Membership('', -1, null, [$records[0]->tp()], []));
            $committer->commitRecords($records);

            Assert::same($kafka->committedOffset($groupId, $topic, 0), 1);
        });
    }
}
