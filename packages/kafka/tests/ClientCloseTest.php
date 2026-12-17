<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Kafka\Consumer\AutoOffsetReset;
use Thesis\Kafka\Exception\ConnectionClosed;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\Testing\Kafka;
use function Thesis\Async\delay;
use function Thesis\Async\timeout;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

final readonly class ClientCloseTest
{
    #[Test]
    public function requestAfterStopFails(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $response = $kafka->client->request(self::apiVersionsRequest());
            Assert::same($response->errorCode, 0);

            $kafka->client->stop();

            Expect
                ::exception(\LogicException::class)
                ->withMessageContaining('stopped')
            ;

            $kafka->client->request(self::apiVersionsRequest());
        });
    }

    #[Test]
    public function stopDuringRequestDoesNotTryOtherBrokers(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->test(static function (Kafka $kafka, Group $group): void {
            [$proxy, $client] = $kafka->proxiedClient();

            // The request connects to the broker that the metadata of the start has named,
            // and the connection waits for the answer to ApiVersions.
            $proxy->delayAnswers(sec(1));
            $request = $group->task(static fn() => $client->request(Kafka::metadataRequest()));
            delay(ms(100));

            $client->stop();

            // Without the closed state the request goes to the seed and gets a response.
            Expect
                ::exception(ConnectionClosed::class)
                ->withMessage('Cluster is closed.')
            ;

            $request->await();
        });
    }

    #[Test]
    public function stopInterruptsSharedConnectionSetup(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->test(static function (Kafka $kafka, Group $group) {
            [$proxy, $client] = $kafka->proxiedClient(requestTimeout: sec(10));
            $accepted = $proxy->accepted;
            $proxy->silence();
            $request = static fn() => thrown(static fn() => $client->request(Kafka::metadataRequest()));
            $first = $group->task($request);
            $second = $group->task($request);
            $kafka->poll(static fn() => $proxy->accepted)
                ->expecting('a connection waiting for ApiVersions')
                ->until(static fn(int $count) => $count > $accepted)
            ;

            $client->stop();
            Assert::instanceOf(timeout(sec(1), $first->await(...)), ConnectionClosed::class);
            Assert::instanceOf(timeout(sec(1), $second->await(...)), ConnectionClosed::class);
            Assert::same($proxy->accepted, $accepted + 1);
        });
    }

    #[Test]
    public function closedConsumersLeaveNoTasks(): void
    {
        Kafka::test(static function (Kafka $kafka): void {
            $topic = $kafka->topic();
            $kafka->producer()->produceSync(new Producer\Record(value: 'r0', topic: $topic));

            /** @var list<Consumer\Record> */
            $records = [];

            $left = $kafka->tasksLeftAfter(static function () use ($kafka, $topic, &$records): void {
                $direct = $kafka->directConsumer(
                    $topic,
                    new Consumer\Config(autoOffsetReset: AutoOffsetReset::Earliest),
                );
                $records = [...$records, ...$kafka->consume($direct, count: 1)];
                $direct->close();

                $group = $kafka->groupConsumer($topic);
                $records = [...$records, ...$kafka->consume($group, count: 1)];
                $group->close();
            });

            Assert::same($left, []);
            Assert::same(
                array_map(
                    static fn(Consumer\Record $record) => [
                        $record->topic,
                        $record->partition,
                        $record->offset,
                        $record->value,
                    ],
                    $records,
                ),
                [[$topic, 0, 0, 'r0'], [$topic, 0, 0, 'r0']],
            );
        });
    }

    private static function apiVersionsRequest(): Generated\ApiVersionsRequest
    {
        return new Generated\ApiVersionsRequest(
            clientSoftwareName: 'thesis-kafka-tests',
            clientSoftwareVersion: 'dev',
        );
    }
}
