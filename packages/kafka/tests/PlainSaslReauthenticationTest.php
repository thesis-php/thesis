<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Kafka\Config\SASLConfig;
use Thesis\Kafka\Exception\ConnectionClosed;
use Thesis\Kafka\Internal\Connection;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\SASL\Plain\PlainAuthenticator;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Kafka\Testing\Setup;
use function Thesis\Async\allSettled;
use function Thesis\Async\checkpoint;
use function Thesis\Async\delay;
use function Thesis\Kafka\Internal\nowNs;
use function Thesis\Time\ms;

final readonly class PlainSaslReauthenticationTest
{
    #[Test]
    public function reauthenticatesBeforeOrdinaryRequestWhenSessionExpired(): void
    {
        self::broker()->test(static function (Kafka $kafka): void {
            $connection = $kafka->connection();

            Assert::int($connection->sessionExpiresAtNs ?? 0)->greaterThan(nowNs());

            $expiredAtNs = nowNs() - 1;
            self::forceSessionExpiresAt($connection, $expiredAtNs);

            $response = self::metadata($connection);

            Assert::same($response->errorCode, 0);
            Assert::count($response->brokers, 1);

            $refreshedNs = $connection->sessionExpiresAtNs ?? 0;

            Assert::int($refreshedNs)->greaterThan(nowNs());
            Assert::int($refreshedNs)->greaterThan($expiredAtNs);
        });
    }

    #[Test]
    public function closesConnectionIfExpiredSessionBypassesRefresh(): void
    {
        self::broker()->test(static function (Kafka $kafka): void {
            $connection = $kafka->connection();

            self::forceSessionExpiresAt($connection, null);

            delay(ms(2500));

            Expect
                ::exception(ConnectionClosed::class)
                ->withMessageContaining('Connection closed by the broker')
            ;

            self::metadata($connection);
        });
    }

    #[Test]
    public function cancelledWaiterDoesNotStopSharedReauthentication(): void
    {
        self::broker()->test(static function (Kafka $kafka): void {
            $connection = $kafka->connection();

            self::forceSessionExpiresAt($connection, nowNs() - 1);

            // Both calls wait for the same re-authentication. The first one runs it and is cancelled.
            $outcomes = allSettled([
                'cancelled' => static function (Group $group) use ($connection) {
                    $call = $group->task(static fn() => self::metadata($connection));
                    checkpoint();
                    $call->cancel();

                    return $call->await();
                },
                'other' => static function () use ($connection) {
                    // The task of the first call starts first.
                    checkpoint();

                    return self::metadata($connection);
                },
            ]);

            Assert::instanceOf($outcomes['cancelled']->error, TaskCancelled::class);
            $response = $outcomes['other']->get();
            Assert::instanceOf($response, Generated\MetadataResponse::class);
            Assert::same($response->errorCode, 0);
            Assert::int($connection->sessionExpiresAtNs ?? 0)->greaterThan(nowNs());

            // The connection stays open for the next calls.
            $response = self::metadata($connection);

            Assert::same($response->errorCode, 0);
            Assert::count($response->brokers, 1);
        });
    }

    private static function broker(): Setup
    {
        return Kafka
            ::connect('kafka-plain-reauth-standalone:9092')
            ->sasl(new SASLConfig([
                new PlainAuthenticator(
                    username: 'broker',
                    password: 'broker-secret',
                ),
            ]))
        ;
    }

    private static function metadata(Connection $connection): Generated\MetadataResponse
    {
        return $connection->call(new Connection\Call(request: Kafka::metadataRequest()));
    }

    /**
     * The property changes only inside the connection, so the test sets it by reflection.
     *
     * @param ?int $expiresAtNs nanoseconds of {@see nowNs()}, null for a session that does not expire
     */
    private static function forceSessionExpiresAt(Connection $connection, ?int $expiresAtNs): void
    {
        new \ReflectionProperty(Connection::class, 'sessionExpiresAtNs')->setValue($connection, $expiresAtNs);
    }
}
