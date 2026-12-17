<?php

declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Kafka\Client;
use Thesis\Kafka\Config;
use Thesis\Kafka\Exception\ProduceTimedOut;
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
        // Each attempt waits for the broker for at most 10 seconds plus the request timeout of the client.
        $producer = $client->createProducer(new Producer\Config(
            defaultTopic: 'events',
            produceTimeout: sec(10),
            produceAttempts: 3,
        ));

        try {
            var_dump($producer->produceSync(new Producer\Record('hello')));
        } catch (ProduceTimedOut $exception) {
            // The broker did not answer any of the 3 attempts.
            echo "No answer for {$exception->topic}-{$exception->partition}\n";
        }

        $producer->close();
    } finally {
        shield(static fn() => timeout(sec(30), $client->stop(...)));
    }
});
