<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\TimedOut;
use Thesis\Kafka\Config\SASLConfig;
use Thesis\Kafka\Exception\RequestTimedOut;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\SASL\Plain\PlainAuthenticator;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\LogRecord;
use Thesis\Kafka\Testing\MemoryLog;
use function Thesis\Async\allSettled;
use function Thesis\Async\timeout;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

final readonly class CancellationTest
{
    #[Test]
    public function requestCancelledWhileConnectingEndsWithCancellation(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->test(static function (Kafka $kafka): void {
            [$proxy, $client] = $kafka->proxiedClient();

            // The client has no connection to the broker that the metadata of the start has named yet,
            // so the cancellation comes while it waits for the answer to ApiVersions.
            $proxy->delayAnswers(sec(1));

            Expect::exception(TimedOut::class);

            timeout(ms(100), static fn() => $client->request(Kafka::metadataRequest()));
        });
    }

    #[Test]
    public function requestCancelledWhileWaitingForResponseEndsWithCancellation(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->test(static function (Kafka $kafka): void {
            [$proxy, $client] = $kafka->proxiedClient();

            // The first request opens a connection to the broker that the metadata of the start has named.
            // The second one uses it.
            $response = $client->request(Kafka::metadataRequest());
            Assert::count($response->brokers, 1);
            $response = $client->request(Kafka::metadataRequest());
            Assert::count($response->brokers, 1);

            // The connection is open now, so the cancellation comes while the request waits for its response.
            $proxy->delayAnswers(sec(1));

            Expect::exception(TimedOut::class);

            timeout(ms(100), static fn() => $client->request(Kafka::metadataRequest()));
        });
    }

    #[Test]
    public function cancelledCallerDoesNotFailConnectOfOtherCaller(): void
    {
        // One seed: the other caller cannot move to the next broker.
        Kafka
            ::connect('kafka-plain-standalone:9092')
            ->sasl(new SASLConfig([
                new PlainAuthenticator(
                    username: 'test',
                    password: 'test-secret',
                ),
            ]))
            ->test(static function (Kafka $kafka): void {
                // Both requests wait for the same new connection to the broker that the metadata of the start
                // has named. The first one connects, and its time limit cancels it while it connects.
                $outcomes = allSettled([
                    'cancelled' => static fn() => $kafka->client->request(Kafka::metadataRequest(), timeout: ms(1)),
                    'other' => static fn() => $kafka->client->request(Kafka::metadataRequest()),
                ]);

                Assert::instanceOf($outcomes['cancelled']->error, RequestTimedOut::class);
                $response = $outcomes['other']->get();
                Assert::instanceOf($response, Generated\MetadataResponse::class);
                Assert::same($response->errorCode, 0);
                Assert::count($response->brokers, 1);
            })
        ;
    }

    #[Test]
    public function closeWhileGroupConsumerJoinsEndsConsumeWithoutError(): void
    {
        /** @var Deferred<null> */
        $discovered = new Deferred();

        // The first join after the coordinator is found loads metadata through the seeds.
        $log = new MemoryLog(static function (LogRecord $record) use ($discovered): void {
            if ($record->message === 'group coordinator discovered' && !$discovered->isDone) {
                $discovered->complete(null);
            }
        });

        Kafka::connect()->logger($log)->test(static function (Kafka $kafka, Group $group) use ($discovered): void {
            $topic = $kafka->topic();
            $consumer = $kafka->groupConsumer($topic);

            $consume = $group->task(static fn() => timeout(sec(10), static function () use ($consumer): array {
                $batches = [];

                foreach ($consumer->consume(Consumer\ConsumeMode::Poll) as $batch) {
                    $batches[] = $batch;
                }

                return $batches;
            }));

            timeout(sec(10), $discovered->await(...));

            $consumer->close();

            Assert::same($consume->await(), []);
        });
    }
}
