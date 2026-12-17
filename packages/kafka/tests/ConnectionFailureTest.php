<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Psr\Log\LogLevel;
use Testo\Assert;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\Settled;
use Thesis\Async\TaskCancelled;
use Thesis\Kafka\Consumer\ConsumeMode;
use Thesis\Kafka\Exception\AllBrokersFailed;
use Thesis\Kafka\Exception\RequestTimedOut;
use Thesis\Kafka\Exception\UnexpectedValue;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\Testing\BrokenPeer;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\LogRecord;
use Thesis\Kafka\Testing\MemoryLog;
use Thesis\Kafka\Testing\PeerFault;
use function Thesis\Async\allSettled;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Async\queue;
use function Thesis\Async\timeout;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use function Thesis\Time\toSecFloat;

/**
 * A client cannot start on a broken peer: it loads no metadata from it. So the tests of a broken peer send
 * their requests through the internal cluster of the kit, which knows only its seeds, as the client does
 * before its start. The tests of a broken connection run on the proxied broker, where every connection
 * of the client goes through the proxy.
 *
 * A failure of a daemon of the client fails the group of the run and so the test: what the older tests
 * checked as errors that reached the event loop.
 */
final readonly class ConnectionFailureTest
{
    private const int CALLERS = 50;
    private const string GROUP = 'thesis-group-connection-failure';

    /**
     * The memory that a failed request may take. It is much smaller than the
     * garbage of {@see BrokenPeer}, so a client that buffers it fails the test.
     */
    private const int MEMORY_MARGIN_BYTES = 8 * 1024 * 1024;

    #[Test]
    public function peerThatClosesConnectionFailsEveryRequest(): void
    {
        Kafka::connect()->timeout(sec(20))->test(static function (Kafka $kafka): void {
            $peer = $kafka->brokenPeer(PeerFault::Close);
            $cluster = $kafka->cluster(seeds: [$peer->endpoint]);
            $request = static fn() => $cluster->request(self::findCoordinatorRequest());

            $failures = self::errors(timeout(sec(10), static fn() => allSettled(array_fill(0, 5, $request))));

            // One more request opens one more connection.
            $more = self::errors(timeout(sec(10), static fn() => allSettled([$request])));
            $failures = [...$failures, ...$more];

            Assert::same(
                self::classes($failures),
                array_fill(0, 6, AllBrokersFailed::class),
                implode("\n", self::describe($failures)),
            );
            Assert::same($peer->accepted, 2);
        });
    }

    #[Test]
    public function closedConnectionFailsCallersThatWaitForAnswers(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->timeout(sec(20))->test(static function (Kafka $kafka): void {
            [$proxy, $client] = $kafka->proxiedClient();

            Assert::same(self::coordinatorKeys($client->request(self::findCoordinatorRequest())), [self::GROUP]);

            // The callers run first and write their requests. Then the connection closes,
            // before the broker answers them.
            queue($proxy->disconnect(...));

            $failures = self::errors(timeout(sec(10), static fn() => allSettled(array_fill(
                0,
                self::CALLERS,
                static fn() => $client->request(self::findCoordinatorRequest()),
            ))));

            Assert::same(
                self::classes($failures),
                array_fill(0, self::CALLERS, AllBrokersFailed::class),
                implode("\n", array_unique(self::describe($failures))),
            );
        });
    }

    #[Test]
    public function silentPeerFailsRequestAfterRequestTimeoutAndLeavesNothing(): void
    {
        Kafka::connect()->timeout(sec(20))->test(static function (Kafka $kafka): void {
            $peer = $kafka->brokenPeer(PeerFault::Stall);
            $cluster = $kafka->cluster(
                seeds: [$peer->endpoint],
                connectTimeout: sec(1),
                requestTimeout: sec(1),
            );

            /** @var array<array-key, \Throwable> */
            $failures = [];
            $elapsed = 0.0;

            $left = $kafka->tasksLeftAfter(static function () use ($cluster, &$failures, &$elapsed): void {
                $start = now();
                $failures = self::errors(allSettled([
                    static fn() => $cluster->request(self::findCoordinatorRequest()),
                ]));
                $elapsed = toSecFloat(now()->sub($start));

                $cluster->close();
            });

            Assert::same($left, []);
            Assert::same(self::classes($failures), [RequestTimedOut::class], implode("\n", self::describe($failures)));
            // The request timeout is 1 s. It still shows a real wait.
            Assert::float($elapsed)->greaterThan(0.9)->lessThan(3.0);
            Assert::same($peer->accepted, 1);
            Assert::same($peer->openConnections, 0);
        });
    }

    #[Test]
    public function garbageFrameLengthFailsRequestWithoutMemoryGrowth(): void
    {
        Kafka::connect()->timeout(sec(20))->test(static function (Kafka $kafka): void {
            $peer = $kafka->brokenPeer(PeerFault::Garbage);
            $cluster = $kafka->cluster(seeds: [$peer->endpoint], requestTimeout: sec(2));

            // The peer runs in this process, so the peak also counts its own buffers.
            memory_reset_peak_usage();
            $before = memory_get_usage();

            $failures = self::errors(allSettled([static fn() => $cluster->request(self::findCoordinatorRequest())]));

            $growth = memory_get_peak_usage() - $before;

            Assert::true(
                $growth < self::MEMORY_MARGIN_BYTES,
                \sprintf(
                    'Memory grew by %d bytes during the request. The peer sent %d bytes of garbage.',
                    $growth,
                    BrokenPeer::GARBAGE_BYTES,
                ),
            );
            Assert::same(self::classes($failures), [UnexpectedValue::class], implode("\n", self::describe($failures)));
            Assert::same($peer->accepted, 1);
            Assert::same(
                $kafka->poll(static fn() => $peer->openConnections)->until(static fn(int $open) => $open === 0),
                0,
            );
        });
    }

    #[Test]
    public function consumerClosedWhileConnectingLeavesNoConnection(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->timeout(sec(20))->test(static function (Kafka $kafka): void {
            [$proxy, $client] = $kafka->proxiedClient();
            $consumer = $kafka->groupConsumer('thesis-it-never-created', client: $client);

            // The broker never answers on a new connection.
            $proxy->silence();
            $before = $proxy->openConnections;

            $left = $kafka->tasksLeftAfter(static function () use ($kafka, $proxy, $consumer, $before): void {
                // How consume() ends after close() is not a part of this test.
                allSettled([
                    'consume' => static fn() => timeout(sec(10), static function () use ($consumer): void {
                        foreach ($consumer->consume(ConsumeMode::Poll) as $_);
                    }),
                    'close' => static function () use ($kafka, $proxy, $consumer, $before): void {
                        $kafka
                            ->poll(static fn() => $proxy->openConnections)
                            ->expecting('a connection of the consumer')
                            ->until(static fn(int $open) => $open > $before)
                        ;

                        $consumer->close();
                    },
                ]);
            });

            Assert::same($left, []);
            Assert::same($proxy->openConnections, $before);
        });
    }

    #[Test]
    public function timedOutRequestDoesNotLeaveSilentConnectionInUse(): void
    {
        Kafka::connect(Kafka::PROXIED_BROKER)->timeout(sec(20))->test(static function (Kafka $kafka): void {
            [$proxy, $client] = $kafka->proxiedClient(requestTimeout: sec(1));

            Assert::same(self::coordinatorKeys($client->request(self::findCoordinatorRequest())), [self::GROUP]);

            // The connection stays open, but the broker never answers on it.
            $proxy->stall();

            $failures = self::errors(allSettled([static fn() => $client->request(self::findCoordinatorRequest())]));

            Assert::same(self::classes($failures), [RequestTimedOut::class], implode("\n", self::describe($failures)));

            // The next request gets a new connection that works.
            Assert::same(self::coordinatorKeys($client->request(self::findCoordinatorRequest())), [self::GROUP]);
        });
    }

    #[Test]
    public function earlyCancellationDoesNotCloseIdleConnection(): void
    {
        $log = new MemoryLog();

        $setup = Kafka::connect(Kafka::PROXIED_BROKER)->logger($log)->timeout(sec(20));

        $setup->test(static function (Kafka $kafka) use ($log): void {
            [$proxy, $client] = $kafka->proxiedClient(requestTimeout: sec(1));

            Assert::same(self::coordinatorKeys($client->request(self::findCoordinatorRequest())), [self::GROUP]);
            $accepted = $proxy->accepted;

            // The connection stays idle for longer than the request timeout.
            delay(ms(1500));

            // The caller stops waiting at once, for its own reason. The broker is fine.
            $failures = self::errors(allSettled([
                static function (Group $group) use ($client) {
                    $request = $group->task(static fn() => $client->request(self::findCoordinatorRequest()));
                    queue($request->cancel(...));

                    return $request->await();
                },
            ]));

            Assert::same(self::classes($failures), [TaskCancelled::class], implode("\n", self::describe($failures)));

            // The next request uses the same connection.
            Assert::same(self::coordinatorKeys($client->request(self::findCoordinatorRequest())), [self::GROUP]);
            Assert::same($proxy->accepted, $accepted);
            Assert::same(
                array_map(static fn(LogRecord $record) => $record->message, $log->records(level: LogLevel::WARNING)),
                [],
            );
        });
    }

    /**
     * @param array<array-key, Settled<mixed>> $outcomes
     * @return list<\Throwable>
     */
    private static function errors(array $outcomes): array
    {
        $errors = [];

        foreach ($outcomes as $outcome) {
            Assert::instanceOf($outcome->error, \Throwable::class);
            $errors[] = $outcome->error;
        }

        return $errors;
    }

    /**
     * @param array<array-key, \Throwable> $errors
     * @return list<string> class and message of each error
     */
    private static function describe(array $errors): array
    {
        return array_values(array_map(
            static fn(\Throwable $error) => \sprintf('%s: %s', $error::class, $error->getMessage()),
            $errors,
        ));
    }

    /**
     * @param array<array-key, \Throwable> $errors
     * @return list<string>
     */
    private static function classes(array $errors): array
    {
        return array_values(array_map(get_debug_type(...), $errors));
    }

    /**
     * FindCoordinator goes to a seed broker and does not load metadata, so
     * a cluster of a broken peer never learns other brokers.
     */
    private static function findCoordinatorRequest(): Generated\FindCoordinatorRequest
    {
        return new Generated\FindCoordinatorRequest(
            key: self::GROUP,
            keyType: 0,
            coordinatorKeys: [self::GROUP],
        );
    }

    /**
     * @return list<string>
     */
    private static function coordinatorKeys(Generated\FindCoordinatorResponse $response): array
    {
        return array_map(
            static fn(Generated\FindCoordinatorResponse\Coordinator $coordinator) => $coordinator->key,
            $response->coordinators,
        );
    }
}
