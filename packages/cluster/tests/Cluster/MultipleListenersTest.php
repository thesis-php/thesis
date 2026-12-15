<?php

declare(strict_types=1);

namespace Thesis\Cluster;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Cluster;
use Thesis\Cluster\Internal\Child;
use Thesis\Io\Buffer;
use Thesis\Net\InetAddress;
use Thesis\Net\ListenFailed;
use Thesis\Net\Socket;
use function Thesis\Async\timeout;
use function Thesis\Net\connect;
use function Thesis\Net\listen;
use function Thesis\Time\sec;

#[Test]
final class MultipleListenersTest
{
    public function opensAndClosesOneHandoffChannelPerListener(): void
    {
        timeout(sec(5), static function (Group $group) {
            $child = Child::launch(
                $group,
                [PHP_BINARY, '-r', 'sleep(10);'],
                Distribution::RoundRobin,
                listeners: 2,
                cpu: null,
            );
            Assert::count($child->channels, 2);
            assertUnbufferedControl($child->control);
            $child->close();
            Assert::true($child->control->isClosed);

            foreach ($child->channels as $channel) {
                Assert::null($channel->receive());
            }
        });
    }

    public function roundRobinRotatesIndependentlyOnEachPortAcrossTheSameWorkers(): void
    {
        timeout(sec(5), static function (Group $group) {
            $cluster = self::cluster(Distribution::RoundRobin);
            [$first, $second] = self::start($cluster, $group);

            $clients = [];
            [$clients[], $pid0] = self::open($first, 0, 0);
            [$clients[], $otherPortPid0] = self::open($second, 1, 0);
            [$clients[], $pid1] = self::open($first, 0, 1);
            [$clients[], $otherPortPid1] = self::open($second, 1, 1);
            Assert::same($pid0, $otherPortPid0);
            Assert::same($pid1, $otherPortPid1);
            Assert::notSame($pid0, $pid1);

            $cluster->stop();
            Assert::same($cluster->addresses, []);
            Assert::null($cluster->address);

            foreach ($clients as $client) {
                Assert::null($client->read(1));
                $client->close();
            }
        });
    }

    public function leastConnectionsCountsClientsOnBothPorts(): void
    {
        timeout(sec(5), static function (Group $group) {
            $cluster = self::cluster(Distribution::LeastConnections);
            [$first, $second] = self::start($cluster, $group);
            $clients = [];
            [$clients[]] = self::open($first, 0, 0);
            [$leaving, $pid1] = self::open($second, 1, 1);
            $leaving->closeWrite();
            Assert::null($leaving->read(1));
            $leaving->close();

            // Until the close report arrives, each pair goes to workers 0 and 1 in order.
            // Keep both clients open so only that report can give worker 1 the first turn.
            while (true) {
                [$clients[], $pid] = self::open($first, 0);

                if ($pid === $pid1) {
                    break;
                }

                [$clients[]] = self::open($first, 0, 1);
            }

            foreach ($clients as $client) {
                $client->close();
            }

            $cluster->stop();
        });
    }

    public function reusePortSharesBothEphemeralPorts(): void
    {
        timeout(sec(5), static function (Group $group) {
            $cluster = self::cluster(Distribution::ReusePort);
            [$first, $second] = self::start($cluster, $group);

            foreach ([$first, $second] as $index => $address) {
                [$client] = self::open($address, $index);
                $client->close();
            }

            $cluster->stop();

            foreach ([$first, $second] as $address) {
                listen($address->ip, $address->port)->close();
            }
        });
    }

    public function failedSecondBindReleasesTheFirstListenerAndAllowsRetry(): void
    {
        timeout(sec(5), static function (Group $group) {
            $blocked = listen('127.0.0.1', 0);
            $address = $blocked->address;
            \assert($address instanceof InetAddress);
            $cluster = self::cluster(Distribution::RoundRobin, $address);
            $before = get_resources('stream');
            Assert::instanceOf(thrown(static fn() => $cluster->start($group)), ListenFailed::class);
            Assert::same($cluster->addresses, []);
            Assert::same(array_diff_key(get_resources('stream'), $before), []);
            $blocked->close();

            [, $second] = self::start($cluster, $group);
            Assert::same($second->port, $address->port);
            $cluster->stop();
        });
    }

    private static function cluster(Distribution $distribution, ?InetAddress $second = null): Cluster
    {
        $code = <<<'PHP'
            require $argv[1];
            Thesis\Async\async(static function (Thesis\Async\Group $group) {
                $worker = Thesis\Cluster\Worker::connect();
                $listeners = [1 => $worker->listen(1), 0 => $worker->listen()];
                foreach ($listeners as $index => $listener) {
                    $group->daemon(static function (Thesis\Async\Group $clients) use ($listener, $index, $worker) {
                        while (null !== $client = $listener->accept()) {
                            $client->write(pack('CCnN', $index, $worker->index, $listener->address->port, getmypid()));
                            $clients->daemon(static function () use ($client) {
                                try {
                                    $client->read(1);
                                } finally {
                                    $client->close();
                                }
                            });
                        }
                    });
                }
                $worker->ready();
                $worker->awaitStop();
                foreach ($listeners as $listener) {
                    $listener->close();
                }
            });
            PHP;

        return new Cluster(
            bind: [new InetAddress('127.0.0.1', 0), $second ?? new InetAddress('127.0.0.1', 0)],
            command: [PHP_BINARY, '-r', $code, '--', \dirname(__DIR__, 4) . '/vendor/autoload.php'],
            workers: 2,
            distribution: $distribution,
        );
    }

    /**
     * @return array{InetAddress, InetAddress}
     */
    private static function start(Cluster $cluster, Group $group): array
    {
        Assert::same($cluster->addresses, []);
        $cluster->start($group);
        $addresses = $cluster->addresses;
        Assert::count($addresses, 2);
        \assert(isset($addresses[0], $addresses[1]));
        Assert::same($cluster->address, $addresses[0]);
        Assert::notSame($addresses[0]->port, $addresses[1]->port);

        return [$addresses[0], $addresses[1]];
    }

    /**
     * @return array{Socket, int}
     */
    private static function open(InetAddress $address, int $listener, ?int $worker = null): array
    {
        $socket = connect($address->ip, $address->port);
        $reply = new Buffer();
        $reply->fill($socket, 8);
        Assert::same($reply->readUint8(), $listener);
        $index = $reply->readUint8();

        if ($worker !== null) {
            Assert::same($index, $worker);
        } else {
            Assert::true($index === 0 || $index === 1);
        }
        Assert::same($reply->readUint16(), $address->port);

        return [$socket, $reply->readUint32()];
    }
}
