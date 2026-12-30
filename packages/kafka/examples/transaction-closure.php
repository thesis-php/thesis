<?php

declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Kafka\Client;
use Thesis\Kafka\Config;
use Thesis\Kafka\Producer;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Protocol\Generated\CreateTopicsRequest;
use Thesis\Kafka\Protocol\Generated\CreateTopicsRequest\CreatableTopic;
use Thesis\Kafka\Transaction;
use function Thesis\Async\async;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Time\sec;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$client = new Client(new Config(seeds: ['kafka-1:9092', 'kafka-2:9092', 'kafka-3:9092']));

async(static function (Group $group) use ($client) {
    $client->start($group);

    try {
        $created = $client->request(new CreateTopicsRequest(
            topics: [
                new CreatableTopic('orders', 1, 1, [], []),
                new CreatableTopic('jobs', 1, 1, [], []),
            ],
            timeoutMs: 10_000,
            validateOnly: false,
        ));

        foreach ($created->topics as $topic) {
            if ($topic->errorCode !== 0 && $topic->errorCode !== ErrorCode::TopicAlreadyExists->value) {
                throw new RuntimeException("Cannot create {$topic->name}. {$topic->errorMessage}");
            }
        }

        $producer = $client->createTransactionalProducer('automatic-orders-1', new Producer\Config('orders'));

        // Both records commit together. Throwing from the callback aborts both.
        $orderId = $producer->transactional(static function (Transaction $tx): string {
            $tx->produce(new Producer\Record('paid', key: 'order-43'));
            $tx->produce(new Producer\Record('issue receipt', key: 'order-43', topic: 'jobs'));

            return 'order-43';
        });

        echo "Committed {$orderId} and its receipt job\n";
        $producer->close();
    } finally {
        shield(static fn() => timeout(sec(30), $client->stop(...)));
    }
});
