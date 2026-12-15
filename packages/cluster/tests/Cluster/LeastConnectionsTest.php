<?php

declare(strict_types=1);

namespace Thesis\Cluster;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Cluster;
use Thesis\Io\Buffer;
use Thesis\Net\InetAddress;
use Thesis\Net\Socket;
use function Thesis\Async\delay;
use function Thesis\Async\timeout;
use function Thesis\Net\connect;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
final class LeastConnectionsTest
{
    public function shutdownKeepsTheChannelOpenForAReportAlreadyInFlight(): void
    {
        $code = <<<'PHP'
            $control = fopen('php://fd/3', 'r+');
            [, $mode, $address] = explode(' ', fgets($control));
            if ($mode !== 'least-connections') {
                exit(1);
            }
            fwrite($control, 'R' . pack('n', (int) explode(':', $address)[1]));
            if (fread($control, 1) !== 'S') {
                exit(2);
            }
            exit(fwrite($control, pack('N', 1)) === 4 ? 0 : 3);
            PHP;
        $cluster = new Cluster(
            bind: new InetAddress('127.0.0.1', 0),
            command: [PHP_BINARY, '-r', $code],
            workers: 1,
            distribution: Distribution::LeastConnections,
        );

        timeout(sec(5), static function (Group $group) use ($cluster) {
            $cluster->start($group);
            $cluster->stop();
            Assert::null($cluster->address);
        });
    }

    public function balancesNewConnectionsAfterUnevenClosuresAndRotatesOnTies(): void
    {
        Assert::same(Distribution::LeastConnections->value, 'least-connections');

        timeout(sec(5), static function (Group $group) {
            $code = 'require $argv[1]; Thesis\Cluster\TestWorker::run("normal");';
            $cluster = new Cluster(
                bind: new InetAddress('127.0.0.1', 0),
                command: [PHP_BINARY, '-r', $code, '--', \dirname(__DIR__, 4) . '/vendor/autoload.php'],
                workers: 3,
                distribution: Distribution::LeastConnections,
            );
            $cluster->start($group);
            $address = $cluster->address;
            \assert($address !== null);

            $clients = [self::open($address, 0)];
            $leaving = [self::open($address, 1)];
            $clients[] = self::open($address, 2);
            $clients[] = self::open($address, 0);
            $leaving[] = self::open($address, 1);

            foreach ($leaving as $socket) {
                $socket->closeWrite();
            }

            foreach ($leaving as $socket) {
                Assert::null($socket->read(1));
                $socket->close();
            }

            // The peer can see EOF before the supervisor receives the worker's batch of closes.
            delay(ms(50));

            // With counts [2, 0, 1], worker 1 goes first. Then 1 and 2 tie and the next turn belongs to 2.
            $clients[] = self::open($address, 1);
            $clients[] = self::open($address, 2);
            $clients[] = self::open($address, 1);

            foreach ([0, 2, 0, 1, 2, 1] as $index => $worker) {
                self::assertWorker($clients[$index], $worker);
            }

            $cluster->stop();
            Assert::null($cluster->address);

            foreach ($clients as $socket) {
                Assert::null($socket->read(1));
                $socket->close();
            }
        });
    }

    private static function open(InetAddress $address, int $worker): Socket
    {
        $socket = connect($address->ip, $address->port);
        self::assertWorker($socket, $worker);

        return $socket;
    }

    private static function assertWorker(Socket $socket, int $worker): void
    {
        $socket->write("GET / HTTP/1.1\r\nHost: example.org\r\n\r\n");
        $response = new Buffer();
        $response->fillUntil($socket, "\r\n\r\n");
        $headers = $response->readUntil("\r\n\r\n");
        \assert($headers !== null);
        Assert::string($headers)->startsWith('HTTP/1.1 200 ');
        $response->fill($socket, 1);
        Assert::same($response->read(1), (string) $worker);
    }
}
