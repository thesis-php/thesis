<?php

declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Async\TimedOut;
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
        $producer = $client->createProducer(new Producer\Config(defaultTopic: 'events'));

        $results = [];

        for ($i = 0; $i < 10; ++$i) {
            $results[$i] = $producer->produce(new Producer\Record("record={$i}"));
        }

        // Wait at most 5 seconds for the records. The records that are not delivered by then
        // fail with ProducerClosed, and the producer is closed anyway.
        try {
            timeout(sec(5), $producer->close(...));
        } catch (TimedOut) {
            echo "Some records were not delivered in 5 seconds.\n";
        }

        // Every record has its result now: close() has delivered it or given it up.
        foreach ($results as $i => $result) {
            try {
                $produced = $result->await();
                echo "record={$i}: delivered to partition {$produced->partition} at offset {$produced->offset}\n";
            } catch (Exception $error) {
                echo "record={$i}: not delivered: {$error->getMessage()}\n";
            }
        }
    } finally {
        shield(static fn() => timeout(sec(30), $client->stop(...)));
    }
});
