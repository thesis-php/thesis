<?php

declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Kafka\Client;
use Thesis\Kafka\Config;
use Thesis\Kafka\Consumer;
use Thesis\Kafka\Exception;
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
        $consumer = $client->createConsumer(['events'], new Consumer\Config(
            pollTimeout: sec(1),
            group: new Consumer\GroupConfig(groupId: 'thesis-consumer'),
        ));

        // Ctrl+C closes the consumer: the loop below then ends without an exception.
        $group->daemon(static function () use ($consumer) {
            awaitShutdownSignal();
            $consumer->close();
        });

        while (true) {
            try {
                foreach ($consumer->consume(Consumer\ConsumeMode::Poll) as $batch) {
                    var_dump($batch);
                }

                $consumer->commitUncommitted();
            } catch (Exception\CommitRejected) {
                // A rebalance: the new owner of these partitions reads the records again.
            } catch (Exception\ConsumerClosed) {
                // close() was called by the signal task above.
                break;
            }
        }
    } finally {
        shield(static fn() => timeout(sec(30), $client->stop(...)));
    }
});
