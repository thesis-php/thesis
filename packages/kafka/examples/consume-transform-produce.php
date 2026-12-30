<?php

declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Kafka\Client;
use Thesis\Kafka\Config;
use Thesis\Kafka\Consumer;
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
                new CreatableTopic('order-items', 1, 1, [], []),
                new CreatableTopic('order-totals', 1, 1, [], []),
            ],
            timeoutMs: 10_000,
            validateOnly: false,
        ));

        foreach ($created->topics as $topic) {
            if ($topic->errorCode !== 0 && $topic->errorCode !== ErrorCode::TopicAlreadyExists->value) {
                throw new RuntimeException("Cannot create {$topic->name}. {$topic->errorMessage}");
            }
        }

        // Seed one input record so the example can run on its own.
        $source = $client->createProducer(new Producer\Config('order-items'));
        $source->produceSync(new Producer\Record('{"quantity":3,"unitPriceCents":1250}', key: 'order-44'));
        $source->close();

        $session = $client->createTransactSession(
            topics: 'order-items',
            transactionalId: 'order-totals-1',
            consumer: new Consumer\Config(
                isolationLevel: Consumer\IsolationLevel::ReadCommitted,
                group: new Consumer\GroupConfig('calculate-totals'),
            ),
            producer: new Producer\Config('order-totals'),
        );

        // process() commits the input offsets and the output records together.
        $session->process(static function (array $batch, Transaction $tx) use ($session): void {
            foreach ($batch as $record) {
                $item = json_decode($record->value ?? '', true, flags: JSON_THROW_ON_ERROR);

                if (!is_array($item) || !is_int($item['quantity'] ?? null) || !is_int($item['unitPriceCents'] ?? null)) {
                    throw new UnexpectedValueException('Expected an integer quantity and unitPriceCents.');
                }

                $total = $item['quantity'] * $item['unitPriceCents'];
                $tx->produce(new Producer\Record(
                    value: json_encode(['totalCents' => $total], JSON_THROW_ON_ERROR),
                    key: $record->key,
                ));
            }

            // Stop after this batch for the demo. A worker can keep processing by omitting this call.
            $session->close();
        });

        // Read the committed result as a downstream service would.
        $reader = $client->createConsumer('order-totals', new Consumer\Config(
            isolationLevel: Consumer\IsolationLevel::ReadCommitted,
            group: new Consumer\GroupConfig('display-totals'),
        ));

        foreach ($reader->consume() as $batch) {
            foreach ($batch as $record) {
                echo "{$record->key} {$record->value}\n";
            }

            $reader->commitRecords($batch);
            break;
        }

        $reader->close();
    } finally {
        shield(static fn() => timeout(sec(30), $client->stop(...)));
    }
});
