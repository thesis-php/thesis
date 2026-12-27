<?php

declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Kafka\Client;
use Thesis\Kafka\Compressor\Zstd;
use Thesis\Kafka\Config;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Producer;
use function Thesis\Async\async;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Time\sec;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

async(static function (Group $group) {
    $client = new Client(new Config(seeds: ['kafka-1:9092']));
    $client->start($group);

    try {
        $producer = $client->createProducer(new Producer\Config(defaultTopic: 'events', compressor: new Zstd()));
        $sent = $producer->produceSync(new Producer\Record('hello'));
        $consumer = $client->createConsumer('events', new Consumer\Config(maxDecompressedBytes: 8 << 20));

        foreach ($consumer->consume() as $batch) {
            foreach ($batch as $record) {
                if ($record->partition === $sent->partition && $record->offset === $sent->offset) {
                    var_dump($record->value);

                    return;
                }
            }
        }
    } finally {
        shield(static fn() => timeout(sec(30), $client->stop(...)));
    }
});
