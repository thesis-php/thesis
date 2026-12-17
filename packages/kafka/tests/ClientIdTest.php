<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Kafka\Testing\Kafka;

final readonly class ClientIdTest
{
    #[Test]
    public function coordinatorSeesDefaultAndCustomClientIds(): void
    {
        Kafka::test(static function (Kafka $kafka, Group $group): void {
            $topic = $kafka->topic();
            $kafka->producer()->produceSync(new Producer\Record('value', topic: $topic));

            foreach ([new Config(Kafka::SEEDS), new Config(Kafka::SEEDS, clientId: 'orders')] as $config) {
                $client = new Client($config);
                $client->start($group);

                try {
                    $groupId = $kafka->groupId();
                    $consumer = $kafka->groupConsumer($topic, $groupId, client: $client);
                    $kafka->consume($consumer, count: 1);

                    Assert::same($kafka->describeMembers($groupId)[0]->clientId ?? null, $config->clientId);
                } finally {
                    $client->stop();
                }
            }
        });
    }
}
