<?php

declare(strict_types=1);

namespace Thesis\Net;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\TimedOut;
use function Thesis\Async\async;
use function Thesis\Async\queue;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
final class PeerConnectionTest
{
    public function connectsToTheSelectedPeerAfterCloseAndKeepsTheTlsName(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);
        \assert($server->address instanceof InetAddress);

        try {
            $first = Socket::connect('peer.test', $server->address->port, resolver: new StaticResolver(['127.0.0.1']));
            $server->accept()?->close();
            $first->close();
            $socket = $first->connectPeer();
            $accepted = timeout(sec(2), $server->accept(...));
            \assert($accepted !== null);
            Assert::true(noDelay($socket));
            $certificate = certificate('other.test');

            // The certificate also covers 127.0.0.1, but not the host used for the original connection.
            async(static function (Group $group) use ($socket, $accepted, $certificate) {
                $group->task(static function () use ($accepted, $certificate) {
                    try {
                        $accepted->enableTls(new ServerTls($certificate));
                    } catch (TlsFailed) {
                        // The client can reject the certificate before the server completes its handshake.
                    }
                });
                $error = thrown(static fn() => $socket->enableTls(new ClientTls(caFile: $certificate->certFile)));
                Assert::instanceOf($error, TlsFailed::class);
                Assert::string($error->getMessage())->contains('peer.test');
            });
        } finally {
            $server->close();
        }
    }

    public function opensAnotherConnectionToAUnixListener(): void
    {
        $path = sys_get_temp_dir() . '/thesis-peer-' . bin2hex(random_bytes(4)) . '.sock';
        $server = SocketListener::listenUnix($path);

        try {
            $first = Socket::connectUnix($path);
            $server->accept()?->close();
            $first->close();
            $socket = $first->connectPeer();
            $socket->write('x');
            Assert::same($server->accept()?->read(1), 'x');
            $socket->close();
        } finally {
            $server->close();
        }
    }

    public function refusesAnUnnamedPeer(): void
    {
        [$client, $server] = Socket::pair();
        Expect::exception(ConnectFailed::class);
        $client->connectPeer();
    }

    public function remembersTheDirectoryOfARelativeUnixPath(): void
    {
        $cwd = getcwd();
        \assert($cwd !== false);
        $dir = sys_get_temp_dir();
        $name = 'thesis-peer-' . bin2hex(random_bytes(4)) . '.sock';
        $server = null;

        try {
            Assert::true(chdir($dir));
            $server = SocketListener::listenUnix($name);
            $first = Socket::connectUnix($name);
            $server->accept()?->close();
            $absolute = Socket::connectUnix($dir . '/' . $name);
            $server->accept()?->close();
            Assert::true(chdir('/'));

            foreach ([$first, $absolute] as $original) {
                $second = $original->connectPeer();
                $second->write('x');
                Assert::same($server->accept()?->read(1), 'x');
            }
        } finally {
            Assert::true(chdir($cwd));
            $server?->close();
        }
    }

    public function reconnectsToTheBoundUnixAddressAfterADialAliasIsRemoved(): void
    {
        $path = sys_get_temp_dir() . '/thesis-peer-' . bin2hex(random_bytes(4)) . '.sock';
        $server = SocketListener::listenUnix($path);
        $alias = $path . '-alias';
        symlink($path, $alias);

        try {
            $first = Socket::connectUnix($alias);
            $server->accept()?->close();
            unlink($alias);
            $second = $first->connectPeer();
            $second->write('x');
            Assert::same($server->accept()?->read(1), 'x');
        } finally {
            $server->close();
            @unlink($alias);
        }
    }

    public function reportsAUnixPeerThatNoLongerListens(): void
    {
        $path = sys_get_temp_dir() . '/thesis-peer-' . bin2hex(random_bytes(4)) . '.sock';
        $server = SocketListener::listenUnix($path);
        $first = Socket::connectUnix($path);
        $server->close();
        Expect::exception(ConnectFailed::class)->withMessageContaining($path);
        $first->connectPeer();
    }

    public function reportsTheAddressAndReasonWhenTheConnectFails(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);
        $address = $server->address;
        \assert($address instanceof InetAddress);
        $first = Socket::connect($address->ip, $address->port);
        $accepted = $server->accept();
        $server->close();
        $error = self::assertNoLeak($first->connectPeer(...));
        Assert::instanceOf($error, ConnectFailed::class);
        Assert::string($error->getMessage())->contains("{$address}: Connection refused");
        $accepted?->close();
    }

    public function aLoopFailureClosesOnlyTheNewAttempt(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);
        \assert($server->address instanceof InetAddress);

        try {
            $first = Socket::connect('127.0.0.1', $server->address->port);
            $failure = new \DomainException();
            queue(static fn() => throw $failure);
            Assert::same(self::assertNoLeak($first->connectPeer(...)), $failure);
            $first->write('x');
            Assert::same($server->accept()?->read(1), 'x');
            $first->close();
        } finally {
            $server->close();
        }
    }

    public function aShieldDeadlineClosesTheConnectingStreamAndLeavesTheOriginalOpen(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0, backlog: 1);
        \assert($server->address instanceof InetAddress);

        try {
            $first = Socket::connect('127.0.0.1', $server->address->port);
            // Linux accepts backlog + 1 completed connections before dropping further SYNs.
            $second = timeout(sec(2), $first->connectPeer(...));
            async(static function () use ($first) {
                $error = self::assertNoLeak(static fn() => shield($first->connectPeer(...), timeout: ms(20)));
                Assert::instanceOf($error, TimedOut::class);
            });
            $first->write('x');
            Assert::same($server->accept()?->read(1), 'x');
            $first->close();
            $second->close();
        } finally {
            $server->close();
        }
    }

    /**
     * @param callable(): Socket $connect
     * @param-immediately-invoked-callable $connect
     */
    private static function assertNoLeak(callable $connect): \Throwable
    {
        $enabled = gc_enabled();
        gc_disable();

        try {
            $before = get_resources('stream');
            $error = thrown($connect);
            Assert::same(array_diff_key(get_resources('stream'), $before), []);

            return $error;
        } finally {
            if ($enabled) {
                gc_enable();
            }
        }
    }
}
