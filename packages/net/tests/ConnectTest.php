<?php

declare(strict_types=1);

namespace Thesis\Net;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\TimedOut;
use Thesis\Testo\VirtualTime;
use function Thesis\Async\async;
use function Thesis\Async\block;
use function Thesis\Async\checkpoint;
use function Thesis\Async\now;
use function Thesis\Async\timeout;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
final class ConnectTest
{
    public function connectsToAnIpAddress(): void
    {
        [$client] = tcpPair();

        Assert::false($client->isClosed);
    }

    public function takesIpv6WithBrackets(): void
    {
        $server = SocketListener::listen('[::1]', 0);
        \assert($server->address instanceof InetAddress);

        $socket = Socket::connect('[::1]', $server->address->port);

        Assert::same((string) $socket->remoteAddress, (string) $server->address);
        $server->close();
    }

    public function failsIfRefused(): void
    {
        [$reservation, $port] = self::reservePort();
        Expect
            ::exception(ConnectFailed::class)
            ->withMessage("Failed to connect to 127.0.0.1:{$port}: 127.0.0.1:{$port}: Connection refused")
        ;

        try {
            Socket::connect('127.0.0.1', $port);
        } finally {
            socket_close($reservation);
        }
    }

    /**
     * @param non-empty-string $host
     */
    #[DataSet(['::1'])]
    #[DataSet(['[::1]'])]
    public function reportsABracketedIpv6Endpoint(string $host): void
    {
        [$reservation, $port] = self::reservePort();
        Expect::exception(ConnectFailed::class)->withMessageContaining("Failed to connect to [::1]:{$port}:");

        try {
            Socket::connect($host, $port);
        } finally {
            socket_close($reservation);
        }
    }

    /**
     * @param non-empty-string $ip
     */
    #[DataSet(['::1', new Zone(aaaa: ['::1'], silentA: true)])]
    #[DataSet(['127.0.0.1', new Zone(a: ['127.0.0.1'], silentAaaa: true)])]
    public function connectsWhileTheOtherDnsFamilyIsStillPending(string $ip, Zone $zone): void
    {
        timeout(sec(1), static function (Group $group) use ($ip, $zone) {
            $dns = FakeDns::start($group, ['dual.test' => $zone]);
            $resolver = new HostResolver\Dns([$dns->address], timeout: sec(5), attempts: 1);
            $server = SocketListener::listen($ip, 0);

            try {
                \assert($server->address instanceof InetAddress);
                $socket = Socket::connect('dual.test', $server->address->port, resolver: $resolver);
                Assert::same((string) $socket->remoteAddress, (string) $server->address);
            } finally {
                $server->close();
            }
        });
    }

    public function fallsBackToTheNextAddress(): void
    {
        // Nothing listens on [::1] at the port the OS has picked for 127.0.0.1. A port found free on [::1]
        // and then taken on 127.0.0.1 may be held there by a TCP connection of another test: "Address in use".
        $server = SocketListener::listen('127.0.0.1', 0);
        \assert($server->address instanceof InetAddress);

        $socket = Socket::connect(
            host: 'dual.test',
            port: $server->address->port,
            resolver: new StaticResolver(['::1', '127.0.0.1']),
        );

        Assert::same((string) $socket->remoteAddress, (string) $server->address);
        $server->close();
    }

    public function listsEveryFailedAttempt(): void
    {
        [$reservation, $port] = self::reservePort();
        Expect::exception(ConnectFailed::class)->withMessage(
            "Failed to connect to dual.test:{$port}: [::1]:{$port}: Connection refused; "
            . "127.0.0.1:{$port}: Connection refused",
        );

        try {
            Socket::connect('dual.test', $port, resolver: new StaticResolver(['::1', '127.0.0.1']));
        } finally {
            socket_close($reservation);
        }
    }

    #[VirtualTime]
    public function keepsTheSocketHandedOffAsTheNextAttemptBecomesDue(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);
        \assert($server->address instanceof InetAddress);
        // Let the first connection hand off its socket, then cross the deadline before the receiver resumes.
        $port = $server->address->port;
        $socket = async(static function (Group $group) use ($port) {
            $group->task(static function () {
                checkpoint();
                checkpoint();
                block(ms(251));
            });

            return Socket::connect(
                host: 'dual.test',
                port: $port,
                resolver: new StaticResolver(['127.0.0.1', '127.0.0.2']),
            );
        });

        Assert::same((string) $socket->remoteAddress, (string) $server->address);
    }

    public function startsTheNextAttemptWhileThePreviousHangs(): void
    {
        [$full, $fillers] = self::hangingListener();
        \assert($full->address instanceof InetAddress);
        $port = $full->address->port;

        $server = SocketListener::listen('::1', $port);
        $start = now();

        $socket = timeout(sec(2), static fn() => Socket::connect(
            host: 'dual.test',
            port: $port,
            resolver: new StaticResolver(['127.0.0.1', '::1']),
        ));

        Assert::same((string) $socket->remoteAddress, "[::1]:{$port}");
        $elapsed = now()->sub($start);
        // The bound only tells the delay from an immediate second attempt.
        Assert::true($elapsed >= ms(200));
        Assert::true($elapsed < sec(1));
        $full->close();
        $server->close();
        unset($fillers);
    }

    public function triesTheNextAddressAtOnceIfOneFails(): void
    {
        [$full, $fillers] = self::hangingListener();
        \assert($full->address instanceof InetAddress);
        $port = $full->address->port;
        // nothing listens on [::1] at this port
        $server = SocketListener::listen('127.0.0.2', $port);
        $start = now();

        $socket = timeout(sec(2), static fn() => Socket::connect(
            host: 'triple.test',
            port: $port,
            resolver: new StaticResolver(['127.0.0.1', '::1', '127.0.0.2']),
        ));

        Assert::same((string) $socket->remoteAddress, "127.0.0.2:{$port}");
        // one delay for the address that hangs, none for the one that refuses
        Assert::true(now()->sub($start) < ms(400));
        $full->close();
        $server->close();
        unset($fillers);
    }

    #[DataSet([true])]
    #[DataSet([false])]
    public function turnsNagleOffUnlessAsked(bool $noDelay): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);
        \assert($server->address instanceof InetAddress);

        $socket = Socket::connect('127.0.0.1', $server->address->port, noDelay: $noDelay);

        Assert::same(noDelay($socket), $noDelay);
        $server->close();
    }

    public function wrapsAResolverFailure(): void
    {
        Expect
            ::exception(ConnectFailed::class)
            ->withMessage('Failed to connect to missing.test:80: Host "missing.test" not found.')
            ->withPrevious(DnsFailed::class)
        ;

        Socket::connect('missing.test', 80, resolver: new StaticResolver([]));
    }

    public function reportsDnsFailureDuringConnectionEstablishment(): void
    {
        $error = timeout(sec(1), static function (Group $group) {
            $dns = FakeDns::start($group, []);
            $resolver = new HostResolver\Dns([$dns->address]);

            return thrown(static fn() => Socket::connect('Missing.test', 80, resolver: $resolver));
        });

        Assert::instanceOf($error, ConnectFailed::class);
        Assert::instanceOf($error->getPrevious(), DnsFailed::class);
        Assert::same($error->getMessage(), 'Failed to connect to Missing.test:80: Host "Missing.test" not found.');
    }

    public function isCancellable(): void
    {
        [$full, $fillers] = self::hangingListener();
        \assert($full->address instanceof InetAddress);
        $port = $full->address->port;

        Expect::exception(TimedOut::class);

        try {
            timeout(ms(50), static fn() => Socket::connect('127.0.0.1', $port));
        } finally {
            $full->close();
            unset($fillers);
        }
    }

    public function resolvesWithTheSystemResolver(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);
        \assert($server->address instanceof InetAddress);
        $address = $server->address;

        $accepted = async(static function (Group $group) use ($server, $address) {
            $accepted = $group->task($server->accept(...));
            Socket::connect('localhost', $address->port);

            return $accepted->await();
        });

        Assert::notNull($accepted);
        $server->close();
    }

    /**
     * A listener whose accept queue is full drops SYNs, so a connection to it hangs.
     *
     * @return array{SocketListener, list<mixed>} the listener and the connections that fill its queue, to keep
     */
    private static function hangingListener(): array
    {
        $full = SocketListener::listen('127.0.0.1', 0, backlog: 1);
        \assert($full->address instanceof InetAddress);
        $fillers = [];

        for ($i = 0; $i < 3; ++$i) {
            $fillers[] = stream_socket_client(
                address: "tcp://127.0.0.1:{$full->address->port}",
                error_code: $errno,
                error_message: $error,
                timeout: null,
                flags: STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
            );
        }

        return [$full, $fillers];
    }

    /**
     * Reserve a port on both loopback families without listening, so connects to it are refused.
     *
     * @return array{\Socket, int<1, 65535>}
     */
    private static function reservePort(): array
    {
        $socket = socket_create(AF_INET6, SOCK_STREAM, SOL_TCP);
        \assert($socket !== false);
        socket_set_option($socket, IPPROTO_IPV6, IPV6_V6ONLY, 0);
        socket_bind($socket, '::', 0);
        socket_getsockname($socket, $ip, $port);
        \assert(\is_int($port) && $port > 0 && $port <= 65535);

        return [$socket, $port];
    }
}
