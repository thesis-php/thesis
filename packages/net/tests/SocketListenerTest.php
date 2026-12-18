<?php

declare(strict_types=1);

namespace Thesis\Net;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Channel;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Testo\VirtualTime;
use function Thesis\Async\async;
use function Thesis\Async\block;
use function Thesis\Async\checkpoint;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Async\onTimer;
use function Thesis\Async\shield;
use function Thesis\Async\timeout;
use function Thesis\Async\timeoutOr;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class SocketListenerTest
{
    public function listensOnAFreePort(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);

        Assert::instanceOf($server->address, InetAddress::class);
        Assert::true($server->address->port > 0);
        $server->close();
    }

    public function closeEndsAWaitingAccept(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);

        $accepted = async(static function (Group $group) use ($server) {
            $accepted = $group->task($server->accept(...));
            checkpoint();
            $server->close();

            return $accepted->await();
        });

        Assert::null($accepted);
        Assert::true($server->isClosed);
        Assert::null($server->accept());
    }

    public function acceptIsCancellable(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);

        Assert::same(timeoutOr(ms(10), $server->accept(...), default: 'cancelled'), 'cancelled');
        $server->close();
    }

    public function closeWakesWaitersWithoutAccepting(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);

        async(static function (Group $group) use ($server) {
            $closing = $group->task($server->awaitClose(...));
            $other = $group->task($server->awaitClose(...));
            checkpoint();
            Assert::false($closing->isDone);
            Assert::false($other->isDone);

            $server->close();
            $closing->await();
            $other->await();
            $server->awaitClose();
            Assert::true($server->isClosed);
        });
    }

    public function acceptsConnectionsUntilClosed(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);
        \assert($server->address instanceof InetAddress);
        $address = $server->address;

        $greetings = async(static function (Group $group) use ($server, $address) {
            $group->task(static function () use ($server) {
                while (null !== $socket = $server->accept()) {
                    $socket->write('hello ' . $socket->read(10));
                    $socket->close();
                }
            });

            $greetings = [];

            foreach (['a', 'b', 'c'] as $name) {
                $client = Socket::connect($address->ip, $address->port);
                $client->write($name);
                $greetings[] = readExactly($client, 7);
            }

            $server->close();

            return $greetings;
        });

        Assert::same($greetings, ['hello a', 'hello b', 'hello c']);
    }

    #[VirtualTime]
    public function backsOffAfterCompetingAcceptsWakeForOneConnection(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);
        $address = 'tcp://' . $server->address;
        timeout(sec(10), static function (Group $group) use ($server, $address) {
            // One connection wakes all accepts. One wins and the others back off.
            // On their retry, the losers wait for readability before starting their next backoff.
            $delays = [0, 5, 0, 10, 0, 20, 0, 40, 0, 80, 0, 160, 0, 320, 0, 640, 0, 1000, 0, 1000];
            /** @var Channel<?Socket> */
            $accepted = new Channel(0);

            foreach ($delays as $_) {
                $group->task(static fn() => $accepted->send($server->accept()));
            }

            checkpoint();

            foreach ($delays as $delay) {
                checkpoint();
                $start = now();
                $client = stream_socket_client($address);
                \assert($client !== false);
                checkpoint();
                checkpoint();
                Assert::notNull($accepted->receive());
                Assert::equals(now()->sub($start), ms($delay));
                fclose($client);
            }
        });
        $server->close();
    }

    #[VirtualTime]
    public function closeAndCancellationReleasePendingAcceptRetries(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);
        async(static function (Group $group) use ($server) {
            $winner = $group->task($server->accept(...));
            $cancelled = $group->task($server->accept(...));
            $shielded = $group->task(static fn() => shield($server->accept(...)));
            $waiting = $group->task($server->accept(...));
            checkpoint();
            $start = now();
            onTimer(ms(1), $server->close(...));
            $shielded->cancel();
            $client = stream_socket_client('tcp://' . $server->address);
            \assert($client !== false);
            Assert::notNull($winner->await());
            fclose($client);

            // Neither the listener nor the timer should retain a cancelled retry.
            /** @var array<int, object> */
            $pending = new \ReflectionProperty(SocketListener::class, 'retries')->getValue($server);
            $references = array_map(\WeakReference::create(...), $pending);
            unset($pending);
            Assert::count($references, 3);

            $cancelled->cancel();
            Assert::instanceOf(thrown($cancelled->await(...)), TaskCancelled::class);
            Assert::false($shielded->isDone);
            Assert::null($waiting->await());
            Assert::instanceOf(thrown($shielded->await(...)), TaskCancelled::class);
            Assert::equals(now()->sub($start), ms(1));

            foreach ($references as $reference) {
                Assert::null($reference->get());
            }
        });
    }

    #[VirtualTime]
    public function closeAndRetryInTheSameTickWakeAnAcceptOnce(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);
        async(static function (Group $group) use ($server) {
            $winner = $group->task($server->accept(...));
            $waiting = $group->task($server->accept(...));
            checkpoint();
            $client = stream_socket_client('tcp://' . $server->address);
            \assert($client !== false);
            Assert::notNull($winner->await());
            fclose($client);

            onTimer(ms(1), $server->close(...));
            block(ms(5));
            Assert::null($waiting->await());
        });
    }

    #[VirtualTime]
    public function acceptsAConnectionAsSoonAsItArrives(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);
        async(static function (Group $group) use ($server) {
            $accepted = $group->task($server->accept(...));
            delay(ms(1));
            $start = now();
            $client = stream_socket_client('tcp://' . $server->address);
            \assert($client !== false);
            checkpoint();
            checkpoint();
            Assert::notNull($accepted->await());
            Assert::equals(now(), $start);
            fclose($client);
        });
        $server->close();
    }

    public function acceptsThatNeverWaitStillLetOtherCallbacksRun(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);
        \assert($server->address instanceof InetAddress);
        $clients = [];

        for ($i = 0; $i < 100; ++$i) {
            $clients[] = Socket::connect('127.0.0.1', $server->address->port);
        }

        $progress = new class {
            /**
             * @var list<?Socket>
             */
            public array $accepted = [];

            public ?int $acceptedWhenTicked = null;
        };
        // A callback of the loop: it runs if the loop has ticked.
        onTimer(ZERO_DURATION, static function () use ($progress) {
            $progress->acceptedWhenTicked = \count($progress->accepted);
        });

        while (\count($progress->accepted) < 100) {
            $progress->accepted[] = $server->accept();
        }

        Assert::true(\is_int($progress->acceptedWhenTicked) && $progress->acceptedWhenTicked < 100);
        $server->close();
    }

    public function failsToListenOnABusyPort(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);
        \assert($server->address instanceof InetAddress);
        Expect::exception(ListenFailed::class)->withMessage(
            "Failed to listen on tcp://{$server->address}: " . socket_strerror(SOCKET_EADDRINUSE),
        );

        try {
            SocketListener::listen('127.0.0.1', $server->address->port);
        } finally {
            $server->close();
        }
    }

    public function sharesAPortWithReusePort(): void
    {
        $first = SocketListener::listen('127.0.0.1', 0, reusePort: true);
        \assert($first->address instanceof InetAddress);

        $second = SocketListener::listen('127.0.0.1', $first->address->port, reusePort: true);

        Assert::same((string) $second->address, (string) $first->address);
        $first->close();
        $second->close();
    }

    public function rejectsAHostName(): void
    {
        Expect::exception(\ValueError::class)->withMessage('"localhost" is not an IP address.');

        SocketListener::listen('localhost', 0);
    }

    public function unixListenerHonorsTheBacklog(): void
    {
        $path = sys_get_temp_dir() . '/thesis-net-' . bin2hex(random_bytes(4)) . '.sock';
        $server = SocketListener::listenUnix($path, backlog: 1);

        try {
            // Linux queues backlog + 1 connections. A non-blocking Unix connect then fails with EAGAIN.
            $first = Socket::connectUnix($path);
            $second = Socket::connectUnix($path);
            $third = socket_create(AF_UNIX, SOCK_STREAM, 0);
            \assert($third !== false);
            Assert::true(socket_set_nonblock($third));
            Assert::false(@socket_connect($third, $path));
            Assert::same(socket_last_error($third), SOCKET_EAGAIN);
        } finally {
            $server->close();
        }
    }

    public function listensOnAUnixSocket(): void
    {
        $path = sys_get_temp_dir() . '/thesis-net-' . bin2hex(random_bytes(4)) . '.sock';
        $server = SocketListener::listenUnix($path);

        $echo = async(static function (Group $group) use ($server, $path) {
            $group->task(static function () use ($server) {
                $socket = $server->accept();
                \assert($socket !== null);
                $socket->write($socket->read(10) ?? throw new \LogicException('Missing echo request.'));
            });
            $client = Socket::connectUnix($path);
            $client->write('ping');

            return readExactly($client, 4);
        });

        Assert::same($echo, 'ping');
        Assert::same((string) $server->address, 'unix:' . $path);
        $server->close();
        Assert::false(file_exists($path));
    }

    public function closingTheOldListenerPreservesItsReplacement(): void
    {
        $path = sys_get_temp_dir() . '/thesis-net-' . bin2hex(random_bytes(4)) . '.sock';
        $old = SocketListener::listenUnix($path);
        unlink($path);
        $replacement = SocketListener::listenUnix($path);

        try {
            $old->close();
            $client = Socket::connectUnix($path);
            $accepted = $replacement->accept();
            $client->write('new');
            \assert($accepted !== null);
            Assert::same(readExactly($accepted, 3), 'new');
        } finally {
            $replacement->close();
        }
    }

    public function closesARelativeUnixPathAfterChangingDirectory(): void
    {
        $cwd = getcwd();
        \assert($cwd !== false);
        $tmp = sys_get_temp_dir();
        $dir = $tmp . '/thesis-net-' . bin2hex(random_bytes(4));
        $name = 'thesis-net-' . bin2hex(random_bytes(4)) . '.sock';
        Assert::true(mkdir($dir));

        try {
            Assert::true(chdir($tmp));
            $server = SocketListener::listenUnix($name);
            file_put_contents($dir . '/' . $name, 'keep');
            Assert::true(chdir($dir));
            $server->close();

            Assert::false(file_exists($tmp . '/' . $name));
            Assert::same(file_get_contents($dir . '/' . $name), 'keep');
        } finally {
            Assert::true(chdir($cwd));
            @unlink($tmp . '/' . $name);
            @unlink($dir . '/' . $name);
            rmdir($dir);
        }
    }

    public function failsToConnectToAMissingUnixSocket(): void
    {
        Expect::exception(ConnectFailed::class)->withMessage(
            'Failed to connect to unix:/nonexistent/thesis.sock: /nonexistent/thesis.sock: No such file or directory',
        );

        Socket::connectUnix('/nonexistent/thesis.sock');
    }
}
