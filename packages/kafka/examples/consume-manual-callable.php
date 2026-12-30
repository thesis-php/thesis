<?php

declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Kafka\Client;
use Thesis\Kafka\Config;
use Thesis\Kafka\ConsumerSession;
use function Thesis\Async\async;
use function Thesis\Async\awaitShutdownSignal;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Time\sec;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$client = new Client(new Config(seeds: ['kafka-1:9092', 'kafka-2:9092', 'kafka-3:9092']));

async(static function (Group $group) use ($client) {
    $client->start($group);

    try {
        $subscription = $client->consume(['events'], static function (array $records, ConsumerSession $session) {
            var_dump($records);
        });

        awaitShutdownSignal();
        $subscription->close();
        $subscription->await();
    } finally {
        shield(static fn() => timeout(sec(30), $client->stop(...)));
    }
});
