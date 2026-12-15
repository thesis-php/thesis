<?php

declare(strict_types=1);

namespace Thesis\Cluster;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Io\Buffer;
use Thesis\Io\Stream;
use Thesis\Io\UnexpectedEof;
use Thesis\Net\InetAddress;
use Thesis\Net\Socket;
use Thesis\Net\SocketChannel;
use function Thesis\Async\checkpoint;
use function Thesis\Async\timeout;
use function Thesis\Net\connect;
use function Thesis\Net\listen;
use function Thesis\Time\sec;

#[Test]
final class WorkerTest
{
    #[DataSet(['0 reuse-port 127.0.0.1:0 1 1', true], 'no delay')]
    #[DataSet(['0 reuse-port 127.0.0.1:0 1 0', false], 'Nagle enabled')]
    public function sharedPortReportsTheBoundAddressAndWaitsForShutdown(string $config, bool $noDelay): void
    {
        timeout(sec(2), static function (Group $group) use ($config, $noDelay) {
            [$worker, $parent] = self::worker($config);
            Assert::same($worker->index, 0);
            Assert::same($worker->distribution, Distribution::ReusePort);
            Assert::instanceOf(thrown($worker->ready(...)), \LogicException::class);
            Assert::instanceOf(thrown($worker->awaitStop(...)), \LogicException::class);

            $listener = $worker->listen();
            Assert::instanceOf(thrown($worker->listen(...)), \LogicException::class);
            $address = $listener->address;
            \assert($address instanceof InetAddress);
            Assert::true($address->port > 0);
            $shared = listen($address->ip, $address->port, reusePort: true);
            $shared->close();
            $worker->ready();
            Assert::instanceOf(thrown($worker->ready(...)), \LogicException::class);
            $reply = new Buffer();
            $reply->fill($parent, 3);
            Assert::same($reply->read(3), 'R' . pack('n', $address->port));

            $client = connect($address->ip, $address->port);
            $socket = $listener->accept();
            \assert($socket !== null);
            Assert::same(self::noDelay($socket), $noDelay);
            $client->close();
            $socket->close();

            // The supervisor closes the channel. When the peer sends data instead, read one byte per wait.
            $parent->write('SS');
            $worker->awaitStop();
            $second = $group->task($worker->awaitStop(...));
            checkpoint();
            Assert::true($second->isDone);
            $second->await();

            $stop = $group->task($worker->awaitStop(...));
            checkpoint();
            Assert::false($stop->isDone);
            $parent->close();
            $stop->await();
            Assert::false($listener->isClosed);
            $listener->close();
        });
    }

    public function cannotReportAClosedListenerAsReady(): void
    {
        [$worker] = self::worker('0 reuse-port 127.0.0.1:0 1 0');
        $worker->listen()->close();
        Assert::instanceOf(thrown($worker->ready(...)), \LogicException::class);
    }

    public function opensChannelsByIndexAndReportsPortsInBindOrder(): void
    {
        [$parent, $control] = self::pair();
        [$first, $http] = self::pair();
        [$second, $https] = self::pair();
        $stream = new Stream($parent);
        $stream->write("3 round-robin 127.0.0.1:8080,[::1]:8443 511 1\n");
        $worker = Worker::fromDescriptors(static fn(int $fd) => match ($fd) {
            3 => $control,
            4 => $http,
            5 => $https,
            default => throw new \LogicException("Unexpected descriptor {$fd}."),
        });
        assertUnbufferedControl(\Closure::bind(static fn() => $worker->control, null, Worker::class)());

        Assert::instanceOf(thrown(static fn() => $worker->listen(-1)), \ValueError::class);
        Assert::instanceOf(thrown(static fn() => $worker->listen(2)), \ValueError::class);
        $tls = $worker->listen(1);
        Assert::same((string) $tls->address, '[::1]:8443');
        Assert::instanceOf(thrown(static fn() => $worker->listen(1)), \LogicException::class);
        Assert::instanceOf(thrown($worker->ready(...)), \LogicException::class);
        $plain = $worker->listen();
        Assert::same((string) $plain->address, '127.0.0.1:8080');
        $worker->ready();
        $reply = new Buffer();
        $reply->fill($stream, 5);
        Assert::same($reply->read(5), 'R' . pack('nn', 8080, 8443));
        fclose($second);
        Assert::null($tls->accept());
        Assert::false($plain->isClosed);
        fclose($first);
        Assert::null($plain->accept());
        $stream->close();
    }

    public function requiresEveryListenerToRemainOpenUntilReady(): void
    {
        [$worker] = self::worker('0 reuse-port 127.0.0.1:0,127.0.0.1:0 1 0');
        $first = $worker->listen();
        $worker->listen(1)->close();
        Assert::instanceOf(thrown($worker->ready(...)), \LogicException::class);
        $first->close();
    }

    public function roundRobinAcceptsTransferredSocketsUntilTheParentClosesTheChannel(): void
    {
        timeout(sec(2), static function (Group $group) {
            [$sender, $receiver] = self::pair();
            $channel = new SocketChannel($sender);
            [$worker, $parent] = self::worker('7 round-robin 127.0.0.1:8080 511 1', $receiver);
            Assert::same($worker->index, 7);
            Assert::same($worker->distribution, Distribution::RoundRobin);
            $listener = $worker->listen();
            Assert::equals($listener->address, new InetAddress('127.0.0.1', 8080));
            $worker->ready();
            $closed = $group->task($listener->awaitClose(...));
            $server = listen('127.0.0.1', 0);
            $address = $server->address;
            \assert($address instanceof InetAddress);
            $client = connect($address->ip, $address->port);
            $socket = $server->accept();
            \assert($socket !== null);
            $channel->send($socket);
            $socket->close();
            $server->close();

            $received = $listener->accept();
            \assert($received !== null);
            $client->write('X');
            Assert::same($received->read(1), 'X');
            $received->close();
            $client->close();
            checkpoint();
            Assert::false($listener->isClosed);
            Assert::false($closed->isDone);

            $channel->close();
            Assert::null($listener->accept());
            Assert::true($listener->isClosed);
            $closed->await();
            $listener->close();
            $parent->close();
        });
    }

    public function leastConnectionsBatchesOnlyLocalClosesAndKeepsListeningForStop(): void
    {
        timeout(sec(2), static function (Group $group) {
            [$sender, $receiver] = self::pair();
            $channel = new SocketChannel($sender);
            [$worker, $parent] = self::worker('2 least-connections 127.0.0.1:8080 511 1', $receiver);
            Assert::same($worker->distribution, Distribution::LeastConnections);
            $listener = $worker->listen();
            $worker->ready();
            $reply = new Buffer();
            $reply->fill($parent, 3);
            Assert::same($reply->read(3), 'R' . pack('n', 8080));
            $stop = $group->task($worker->awaitStop(...));
            $server = listen('127.0.0.1', 0);
            $address = $server->address;
            \assert($address instanceof InetAddress);
            $clients = [];
            $received = [];

            for ($i = 0; $i < 3; ++$i) {
                $clients[] = connect($address->ip, $address->port);
                $socket = $server->accept();
                \assert($socket !== null);
                $channel->send($socket);
                $socket->close();
                $received[] = $listener->accept() ?? throw new \LogicException();
            }

            \assert(isset($received[0], $received[1], $received[2]));
            $received[0]->close();
            $received[0]->close();
            $received[1]->close();
            $reply->fill($parent, 4);
            Assert::same($reply->readUint32(), 2);
            $received[2]->close();
            $reply->fill($parent, 4);
            Assert::same($reply->readUint32(), 1);
            Assert::false($stop->isDone);
            $parent->write('SS');
            $stop->await();
            $worker->awaitStop();
            Assert::false($listener->isClosed);
            $listener->close();
            $server->close();
            $channel->close();
            $parent->close();

            foreach ($clients as $client) {
                $client->close();
            }
        });
    }

    public function closingTheListenerWakesAPendingAccept(): void
    {
        timeout(sec(2), static function (Group $group) {
            [$sender, $receiver] = self::pair();
            [$worker] = self::worker('1 round-robin 127.0.0.1:80 1 0', $receiver);
            $listener = $worker->listen();
            $accepting = $group->task($listener->accept(...));
            checkpoint();
            Assert::false($accepting->isDone);
            $listener->close();
            Assert::null($accepting->await());
            Assert::true($listener->isClosed);
            Assert::null($listener->accept());
            fclose($sender);
        });
    }

    public function missingControlChannelIsAClusterFailure(): void
    {
        $cause = new \ErrorException('Control channel unavailable.');
        $error = thrown(static fn() => Worker::fromDescriptors(static fn() => throw $cause));
        Assert::instanceOf($error, ClusterException::class);
        Assert::same($error->getPrevious(), $cause);
    }

    public function missingSocketChannelIsAClusterFailure(): void
    {
        [$worker] = self::worker('1 round-robin 127.0.0.1:80 1 1');
        $error = thrown($worker->listen(...));
        Assert::instanceOf($error, ClusterException::class);
        Assert::instanceOf($error->getPrevious(), \ErrorException::class);
    }

    #[DataSet(['0 reuse-port 127.0.0.1:80 1'], 'missing flag')]
    #[DataSet(['0 reuse-port 127.0.0.1:80 1 0 extra'], 'extra field')]
    #[DataSet(['-1 reuse-port 127.0.0.1:80 1 0'], 'negative index')]
    #[DataSet(['01 reuse-port 127.0.0.1:80 1 0'], 'non-canonical index')]
    #[DataSet(['0 reuse-port 127.0.0.1:80 0 0'], 'zero backlog')]
    #[DataSet(['0 reuse-port 127.0.0.1:80 -1 0'], 'negative backlog')]
    #[DataSet(['0 reuse-port 127.0.0.1:80 1x 0'], 'invalid backlog')]
    #[DataSet(['0 reuse-port 127.0.0.1:80 1 2'], 'invalid flag')]
    public function rejectsMalformedConfiguration(string $line): void
    {
        $error = thrown(static fn() => self::worker($line));
        Assert::instanceOf($error, ClusterException::class);
        Assert::same($error->getMessage(), 'Invalid worker configuration.');
    }

    #[DataSet(['0 unknown 127.0.0.1:80 1 0'], 'unknown distribution')]
    #[DataSet(['0 reuse-port localhost:80 1 0'], 'invalid IP')]
    #[DataSet(['0 reuse-port 127.0.0.1:80,localhost:443 1 0'], 'invalid second IP')]
    public function reportsBadConfigurationValues(string $line): void
    {
        $error = thrown(static fn() => self::worker($line));
        Assert::instanceOf($error, ClusterException::class);
        Assert::instanceOf($error->getPrevious(), \ValueError::class);
    }

    public function configurationLimitIncludesTheLineEnding(): void
    {
        $error = thrown(static fn() => self::worker(str_repeat('a', 65_535)));
        Assert::instanceOf($error, ClusterException::class);
        Assert::null($error->getPrevious());
        $overflow = thrown(static fn() => self::worker(str_repeat('a', 65_536)));
        Assert::instanceOf($overflow, ClusterException::class);
        Assert::instanceOf($overflow->getPrevious(), \OverflowException::class);
    }

    public function reportsAnIncompleteConfiguration(): void
    {
        [$parent, $control] = self::pair();
        fwrite($parent, '0 round-robin');
        fclose($parent);
        $error = thrown(static fn() => Worker::fromDescriptors(static fn() => $control));
        Assert::instanceOf($error, ClusterException::class);
        Assert::instanceOf($error->getPrevious(), UnexpectedEof::class);
    }

    /**
     * @param resource|null $receiver
     * @return array{Worker, Stream}
     */
    private static function worker(string $config, mixed $receiver = null): array
    {
        [$parent, $control] = self::pair();
        $stream = new Stream($parent);
        $stream->write($config . "\n");
        $worker = Worker::fromDescriptors(static fn(int $fd) => match ($fd) {
            3 => $control,
            4 => $receiver ?? throw new \ErrorException('Socket channel unavailable.'),
            default => throw new \LogicException("Unexpected descriptor {$fd}."),
        });

        return [$worker, $stream];
    }

    /**
     * @return array{resource, resource}
     */
    private static function pair(): array
    {
        $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: 0);
        \assert(isset($pair[0], $pair[1]));

        return [$pair[0], $pair[1]];
    }

    private static function noDelay(Socket $socket): bool
    {
        $stream = \Closure::bind(static fn() => $socket->stream, null, Socket::class)();
        \assert(\is_resource($stream));
        $raw = socket_import_stream($stream);
        \assert($raw !== false);

        return socket_get_option($raw, SOL_TCP, TCP_NODELAY) !== 0;
    }
}
