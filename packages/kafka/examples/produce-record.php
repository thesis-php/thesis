<?php

declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Kafka\Client;
use Thesis\Kafka\Config;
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

        $result = $producer->produce(new Producer\Record('x'));
        $producer->close();
        var_dump($result->await());
    } finally {
        shield(static fn() => timeout(sec(30), $client->stop(...)));
    }
});
