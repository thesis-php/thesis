<?php

declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Kafka\Client;
use Thesis\Kafka\Config;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Exception\DecompressedSizeExceeded;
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
        $producer = $client->createProducer(new Producer\Config(defaultTopic: 'events'));
        $first = $producer->produceSync(new Producer\Record(str_repeat('x', 1024), partition: 0));
        $last = $producer->produceSync(new Producer\Record('hello', partition: 0));

        $consumer = $client->createPartitionConsumer(
            [new Consumer\Partition('events', 0, offset: $first->offset)],
            new Consumer\Config(maxDecompressedBytes: 512),
        );

        while (true) {
            try {
                foreach ($consumer->consume() as $batch) {
                    foreach ($batch as $record) {
                        if ($record->offset === $last->offset) {
                            var_dump($record->value);

                            return;
                        }
                    }
                }

                break;
            } catch (DecompressedSizeExceeded $error) {
                if ($error->partition === null || $error->nextOffset === null) {
                    throw $error;
                }

                echo "Skipping batch at {$error->partition} offset {$error->firstOffset}\n";
                $consumer->seek($error->partition, $error->nextOffset);
            }
        }
    } finally {
        shield(static fn() => timeout(sec(30), $client->stop(...)));
    }
});
