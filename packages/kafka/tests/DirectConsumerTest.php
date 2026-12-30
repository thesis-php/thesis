<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Expect;
use Testo\Retry;
use Testo\Test;
use Thesis\Kafka\Consumer\AutoOffsetReset;
use Thesis\Kafka\Consumer\ConsumeMode;
use Thesis\Kafka\Exception\ConsumerBusy;
use Thesis\Kafka\Exception\InvalidConfiguration;
use Thesis\Kafka\Testing\Kafka;
use function Thesis\Async\all;
use function Thesis\Time\ms;

#[Retry(maxAttempts: 5, markFlaky: true)]
final readonly class DirectConsumerTest
{
    #[Test]
    public function earliestConsumesMessagesProducedEarlier(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer();

            $produced = $producer->produceSync([
                new Producer\Record(value: 'old-0', topic: $topic, partition: 0),
                new Producer\Record(value: 'old-1', topic: $topic, partition: 0),
            ]);

            \assert(\count($produced) === 2);

            Assert::same($produced[0]->offset, 0);
            Assert::same($produced[1]->offset, 1);

            $consumer = $kafka->directConsumer($topic, new Consumer\Config(
                autoOffsetReset: AutoOffsetReset::Earliest,
            ));

            $records = $kafka->consume($consumer, count: 2);
            \assert(\count($records) === 2);

            Assert::count($records, 2);
            Assert::same($records[0]->value, 'old-0');
            Assert::same($records[1]->value, 'old-1');
            Assert::same($records[0]->offset, 0);
            Assert::same($records[1]->offset, 1);
        });
    }

    #[Test]
    public function latestConsumesOnlyMessagesProducedAfterStart(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer();

            $old = $producer->produceSync([
                new Producer\Record(value: 'old-0', topic: $topic, partition: 0),
                new Producer\Record(value: 'old-1', topic: $topic, partition: 0),
            ]);

            \assert(\count($old) === 2);

            Assert::same($old[0]->offset, 0);
            Assert::same($old[1]->offset, 1);

            $consumer = $kafka->directConsumer($topic, new Consumer\Config(
                pollTimeout: ms(200),
                autoOffsetReset: AutoOffsetReset::Latest,
            ));

            $firstPoll = iterator_to_array($consumer->consume(ConsumeMode::Poll), preserve_keys: false);

            Assert::same($firstPoll, []);

            $new = $producer->produceSync([
                new Producer\Record(value: 'new-0', topic: $topic, partition: 0),
                new Producer\Record(value: 'new-1', topic: $topic, partition: 0),
            ]);

            \assert(\count($new) === 2);

            Assert::same($new[0]->offset, 2);
            Assert::same($new[1]->offset, 3);

            $records = $kafka->consume($consumer, count: 2);
            \assert(\count($records) === 2);

            Assert::count($records, 2);
            Assert::same($records[0]->value, 'new-0');
            Assert::same($records[1]->value, 'new-1');
            Assert::same($records[0]->offset, 2);
            Assert::same($records[1]->offset, 3);
        });
    }

    #[Test]
    public function concurrentConsumeThrowsConsumerBusy(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();

            $consumer = $kafka->directConsumer($topic, new Consumer\Config(
                autoOffsetReset: AutoOffsetReset::Latest,
            ));

            Expect
                ::exception(ConsumerBusy::class)
                ->withMessage('consume() is already running on this consumer; only one consume() loop may be active at a time.')
            ;

            // The iterable of the first call is the result of its task, so it holds the consumer.
            all([
                static fn() => $consumer->consume(),
                static fn() => $consumer->consume(),
            ]);
        });
    }

    #[Test]
    public function callbackConsumeProcessesRecords(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer();

            $produced = $producer->produceSync([
                new Producer\Record(value: 'old-0', topic: $topic, partition: 0),
                new Producer\Record(value: 'old-1', topic: $topic, partition: 0),
            ]);

            \assert(\count($produced) === 2);

            $seen = [];

            $subscription = $kafka->subscribe(
                $topic,
                static function (array $records, ConsumerSession $session) use (&$seen): void {
                    foreach ($records as $record) {
                        $seen[] = $record;
                    }

                    if (\count($seen) >= 2) {
                        $session->close();
                    }
                },
            );

            $subscription->await();

            \assert(\count($seen) === 2);

            Assert::count($seen, 2);
            Assert::same($seen[0]->value, 'old-0');
            Assert::same($seen[1]->value, 'old-1');
            Assert::same($seen[0]->offset, 0);
            Assert::same($seen[1]->offset, 1);
        });
    }

    #[Test]
    public function callbackConsumeAwaitRethrowsHandlerFailure(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $producer = $kafka->producer();

            $producer->produceSync(new Producer\Record(
                value: 'boom',
                topic: $topic,
                partition: 0,
            ));

            $subscription = $kafka->subscribe(
                $topic,
                static function (): void {
                    throw new \RuntimeException('handler boom');
                },
                new Consumer\Config(
                    maxWait: ms(1),
                    maxBytes: 20,
                ),
            );

            Expect
                ::exception(\RuntimeException::class)
                ->withMessage('handler boom')
            ;

            $subscription->await();
        });
    }

    #[Test]
    public function noneWithoutGroupIsRejected(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->test(static function (Kafka $kafka): void {
            // A client cannot start on a broken peer. So the client starts behind a proxy, and then every
            // connection to the broker fails. The config is rejected before a request.
            [$proxy, $client] = $kafka->proxiedClient();
            $proxy->disconnect();
            $accepted = $proxy->accepted;
            $config = new Consumer\Config(autoOffsetReset: AutoOffsetReset::None);

            $failures = [];

            try {
                $client->createConsumer('any-topic', $config);
            } catch (InvalidConfiguration $exception) {
                $failures[] = $exception;
            }

            try {
                $client->consume('any-topic', static fn() => null, $config);
            } catch (InvalidConfiguration $exception) {
                $failures[] = $exception;
            }

            Assert::count($failures, 2);
            Assert::same($proxy->accepted, $accepted);

            // With a group the consumer uses the committed offset, so None is fine.
            $topic = $kafka->topic();
            $kafka->groupConsumer($topic, autoOffsetReset: AutoOffsetReset::None);
            $kafka->subscribe(
                $topic,
                static fn() => null,
                $kafka->groupConfig(autoOffsetReset: AutoOffsetReset::None),
            );
        });
    }
}
