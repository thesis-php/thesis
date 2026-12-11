<?php

declare(strict_types=1);

namespace Thesis\Net\Internal;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;
use Thesis\TestoPlugin\VirtualTime;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Net\socketPair;
use function Thesis\Net\thrown;
use function Thesis\Time\ms;

#[Test]
#[VirtualTime]
final class TcpRaceTest
{
    #[DataSet([40, '::1', 40])]
    #[DataSet([60, '127.0.0.1', 50])]
    public function givesIpv6FiftyMillisecondsWhenIpv4ArrivesFirst(int $delay, string $first, int $elapsed): void
    {
        $started = now();
        [$socket, $peer] = socketPair();
        $source = static function (callable $publish) use ($delay) {
            $publish(['127.0.0.1']);
            delay(ms($delay));

            return ['::1', '127.0.0.1'];
        };

        $winner = TcpRace::connect($source, static function (string $ip) use ($socket, $first) {
            Assert::same($ip, $first);

            return $socket;
        });

        Assert::same($winner, $socket);
        Assert::equals(now()->sub($started), ms($elapsed));
        $peer->close();
    }

    public function addsALateFamilyWhileAnEarlierAttemptIsPending(): void
    {
        $started = now();
        [$socket, $peer] = socketPair();
        $source = static function (callable $publish) {
            $publish(['::1', '::2']);
            delay(ms(100));

            return ['::1', '::2', '127.0.0.1'];
        };

        $attempts = [];
        $winner = TcpRace::connect($source, static function (string $ip) use (&$attempts, $socket) {
            $attempts[] = $ip;

            if ($ip === '::1') {
                delay(ms(1000));
            }

            return $socket;
        });

        Assert::same($winner, $socket);
        Assert::same($attempts, ['::1', '127.0.0.1']);
        Assert::equals(now()->sub($started), ms(250));
        $peer->close();
    }

    public function startsIpv4AsSoonAsResolutionFinishes(): void
    {
        $started = now();
        $source = static function (callable $publish) {
            $publish(['127.0.0.1']);
            delay(ms(10));

            return ['127.0.0.1'];
        };

        Assert::same(TcpRace::connect($source, static fn() => 'refused'), 'refused');
        Assert::equals(now()->sub($started), ms(10));
    }

    public function closesTheWinnerIfResolutionCleanupFails(): void
    {
        [$socket, $peer] = socketPair();
        $failure = new \RuntimeException('Resolver cleanup failed.');
        $source = static function (callable $publish) use ($failure) {
            $publish(['::1']);

            try {
                delay(ms(1000));
            } finally {
                throw $failure;
            }
        };

        Assert::same(thrown(static fn() => TcpRace::connect($source, static fn() => $socket)), $failure);
        Assert::true($socket->isClosed);
        $peer->close();
    }
}
