<?php

declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Kafka\Client;
use Thesis\Kafka\Config;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\ConsumerSession;
use Thesis\Logger;
use Thesis\Logger\Formatter\Console;
use Thesis\Logger\StreamHandler;
use function Thesis\Async\async;
use function Thesis\Async\awaitShutdownSignal;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Io\stderr;
use function Thesis\Time\sec;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

// Any PSR-3 logger works. This one is thesis/logger with console output.
$client = new Client(
    new Config(seeds: ['kafka-1:9092', 'kafka-2:9092', 'kafka-3:9092']),
    new Logger(new StreamHandler(stderr(), new Console())),
);

async(static function (Group $group) use ($client) {
    $client->start($group);

    try {
        $subscription = $client->consume(
            ['events'],
            static function (array $records, ConsumerSession $session) {
                var_dump($records);
                $session->commitRecords($records);
            },
            new Consumer\Config(group: new Consumer\GroupConfig(groupId: 'thesis-consumer')),
        );

        awaitShutdownSignal();
        $subscription->close();
        $subscription->join();
    } finally {
        shield(static fn() => timeout(sec(30), $client->stop(...)));
    }
});
