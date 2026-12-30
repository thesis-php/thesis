<?php

declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Kafka\Client;
use Thesis\Kafka\Config;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Producer;
use function Thesis\Async\async;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Time\sec;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$client = new Client(new Config(seeds: ['kafka-1:9092', 'kafka-2:9092', 'kafka-3:9092']));

async(static function (Group $group) use ($client) {
    $client->start($group);

    try {
        $producer = $client->createProducer(new Producer\Config(defaultTopic: 'events', flushManually: true));

        $records = array_map(static fn(int $i) => new Producer\Record("record={$i}"), range(1, 100));
        $results = $producer->produce($records);

        // The records wait in their batches until the flush. It returns once every record has its result.
        $producer->flush();

        $delivered = 0;

        foreach ($results as $result) {
            try {
                $result->await();
                ++$delivered;
            } catch (Exception $error) {
                echo "Not delivered: {$error->getMessage()}\n";
            }
        }

        echo "Delivered {$delivered} records\n";

        $producer->close();
    } finally {
        shield(static fn() => timeout(sec(30), $client->stop(...)));
    }
});
