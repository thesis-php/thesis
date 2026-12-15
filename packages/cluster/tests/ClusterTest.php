<?php

declare(strict_types=1);

namespace Thesis;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Async\TimedOut;
use Thesis\Cluster\ClusterException;
use Thesis\Cluster\Distribution;
use Thesis\Io\Buffer;
use Thesis\Net\InetAddress;
use Thesis\Net\ListenFailed;
use Thesis\Net\Socket;
use function Thesis\Async\checkpoint;
use function Thesis\Async\timeout;
use function Thesis\Cluster\thrown;
use function Thesis\Net\connect;
use function Thesis\Net\listen;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
final class ClusterTest
{
    public function requiresAtLeastOneAddress(): void
    {
        $error = thrown(static fn() => new Cluster(bind: [], command: [PHP_BINARY], workers: 1));
        Assert::instanceOf($error, \ValueError::class);
    }

    public function validatesEveryPortInTheReadinessReply(): void
    {
        $code = <<<'PHP'
            $stream = fopen('php://fd/3', 'r+');
            fgets($stream);
            fwrite($stream, 'R' . pack('nnn', 8000, 8001, 8003));
            sleep(10);
            PHP;
        $cluster = new Cluster(
            bind: [
                new InetAddress('127.0.0.1', 8000),
                new InetAddress('127.0.0.1', 8001),
                new InetAddress('127.0.0.1', 8002),
            ],
            command: [PHP_BINARY, '-r', $code],
            workers: 1,
            distribution: Distribution::ReusePort,
        );
        timeout(sec(5), static function (Group $group) use ($cluster) {
            $error = thrown(static fn() => $cluster->start($group));
            Assert::instanceOf($error, ClusterException::class);
            Assert::string($error->getMessage())->contains('Invalid readiness reply');
            Assert::same($cluster->addresses, []);
        });
    }

    public function roundRobinKeepsEachHttpConnectionOnItsWorker(): void
    {
        timeout(sec(5), static function (Group $group) {
            $cluster = self::cluster(Distribution::RoundRobin);
            Assert::null($cluster->address);
            $before = get_resources('stream');
            $cluster->start($group);
            $address = $cluster->address;
            \assert($address !== null);

            $first = connect($address->ip, $address->port);
            $second = connect($address->ip, $address->port);
            $third = connect($address->ip, $address->port);
            $fourth = connect($address->ip, $address->port);

            Assert::same(self::request($second), '1');
            Assert::same(self::request($first), '0');
            Assert::same(self::request($third), '0');
            Assert::same(self::request($fourth), '1');
            Assert::same(self::request($second), '1');
            Assert::same(self::request($first), '0');

            // Both workers are at their connection limits. Fill the handoff queues so stop() has to
            // interrupt a blocked send. Small send buffers keep the number of clients low.
            $channels = [];

            foreach (array_diff_key(get_resources('stream'), $before) as $stream) {
                if (stream_get_meta_data($stream)['stream_type'] === 'generic_socket') {
                    $channels[] = $stream;
                    $socket = socket_import_stream($stream);
                    \assert($socket !== false);
                    Assert::true(socket_set_option($socket, SOL_SOCKET, SO_SNDBUF, 1024));
                }
            }

            $beforeFlood = get_resources('stream');

            for ($i = 0; $i < 32; ++$i) {
                connect($address->ip, $address->port)->close();
            }

            // Keep the accepted stream alive so reference counting cannot close it on cancellation.
            $pending = array_diff_key(get_resources('stream'), $beforeFlood);
            Assert::count($pending, 1);
            $stopping = $group->task($cluster->stop(...));
            self::awaitListenerShutdown($cluster);

            // The acceptor still has to release the blocked handoff before workers receive EOF.
            Assert::notSame($channels, []);

            foreach ($channels as $channel) {
                Assert::true(\is_resource($channel));
            }
            $stopping->await();
            Assert::false(\is_resource(array_first($pending)));
            $cluster->stop();
            Assert::null($cluster->address);

            foreach ([$first, $second, $third, $fourth] as $socket) {
                Assert::null($socket->read(1));
                $socket->close();
            }
            Assert::instanceOf(thrown(static fn() => $cluster->start($group)), \LogicException::class);
        });
    }

    public function sharesTheFirstWorkersEphemeralPort(): void
    {
        timeout(sec(5), static function (Group $group) {
            $cluster = self::cluster(Distribution::ReusePort, noDelay: false);
            $cluster->stop();
            $cluster->start($group);
            $address = $cluster->address;
            \assert($address !== null);

            $socket = connect($address->ip, $address->port);
            $id = self::request($socket);
            Assert::true($id === '0' || $id === '1');
            Assert::same(self::request($socket), $id);
            $socket->close();

            $cluster->stop();
            $listener = listen($address->ip, $address->port);
            $listener->close();
        });
    }

    public function pinningAssignsAllowedCpusInOrderAndLeavesTheParentAlone(): void
    {
        $cpus = pcntl_getcpuaffinity();
        \assert(\is_array($cpus) && $cpus !== []);
        $expected = \array_slice($cpus, 0, 2);
        \assert($expected !== []);
        $code = <<<'PHP'
            require $argv[1];
            $worker = Thesis\Cluster\Worker::connect();
            $listener = $worker->listen();
            $worker->ready();
            $client = $listener->accept();
            $client->write(pack('N', getmypid()));
            $client->close();
            $worker->awaitStop();
            $listener->close();
            PHP;
        $autoload = \dirname(__DIR__, 3) . '/vendor/autoload.php';
        $cluster = new Cluster(
            bind: new InetAddress('127.0.0.1', 0),
            command: [PHP_BINARY, '-r', $code, '--', $autoload],
            workers: \count($expected),
            pinWorkers: true,
        );

        timeout(sec(5), static function (Group $group) use ($cluster, $expected) {
            $cluster->start($group);
            $address = $cluster->address;
            \assert($address !== null);

            foreach ($expected as $cpu) {
                $socket = connect($address->ip, $address->port);
                $reply = new Buffer();
                $reply->fill($socket, 4);
                Assert::same(pcntl_getcpuaffinity($reply->readUint32()), [$cpu]);
                $socket->close();
            }
            $cluster->stop();
        });
        Assert::same(pcntl_getcpuaffinity(), $cpus);
    }

    public function pinningChecksCpuSupportBeforeBinding(): void
    {
        timeout(sec(5), static function (Group $group) {
            $listener = listen('127.0.0.1', 0);
            $address = $listener->address;
            \assert($address instanceof InetAddress);
            $cluster = new Cluster(bind: $address, command: [PHP_BINARY, '-v'], workers: 1, pinWorkers: true);
            Assert::instanceOf(thrown(static fn() => $cluster->start($group)), ListenFailed::class);

            // PHP reads disable_functions only at startup. Keep the same bootstrap in the new process.
            $code = <<<'PHP_WORKER'
                if ($argv[1] !== '') {
                    require $argv[1];
                }
                require_once $argv[2];
                $address = Thesis\Net\InetAddress::fromString($argv[3]);
                $cluster = new Thesis\Cluster($address, [PHP_BINARY, '-v'], 1, pinWorkers: true);
                try {
                    Thesis\Async\async($cluster->start(...));
                } catch (Thesis\Cluster\ClusterException $error) {
                    exit($error->getMessage() === 'CPU affinity is unavailable.' ? 0 : 1);
                }
                exit(2);
                PHP_WORKER;
            $command = [
                PHP_BINARY, '-d', 'disable_functions=pcntl_setcpuaffinity', '-r', $code, '--',
                (string) \ini_get('auto_prepend_file'), \dirname(__DIR__, 3) . '/vendor/autoload.php', (string) $address,
            ];
            Assert::same(Process::start($group, $command)->awaitExit()->code, 0);
            $listener->close();
        });
    }

    #[DataSet([0, 'Invalid readiness reply from worker 0.'], 'one worker per CPU can start')]
    #[DataSet([1, 'Pinning needs one available CPU per worker.'], 'no CPU for the last worker')]
    public function pinningRequiresADistinctCpuForEachWorker(int $extra, string $expected): void
    {
        $cpus = pcntl_getcpuaffinity();
        \assert(\is_array($cpus) && $cpus !== [] && $extra >= 0);
        // Let the first worker reject its configuration, even on hosts with hundreds of CPUs.
        $cluster = new Cluster(
            bind: new InetAddress('127.0.0.1', 0),
            command: [PHP_BINARY, '-r', 'fwrite(fopen("php://fd/3", "r+"), "bad"); sleep(10);'],
            workers: \count($cpus) + $extra,
            pinWorkers: true,
        );
        timeout(sec(2), static function (Group $group) use ($cluster, $expected) {
            $error = thrown(static fn() => $cluster->start($group));
            Assert::instanceOf($error, ClusterException::class);
            Assert::same($error->getMessage(), $expected);
        });
    }

    #[DataSet([Distribution::ReusePort], 'shared port')]
    #[DataSet([Distribution::RoundRobin], 'round robin')]
    #[DataSet([Distribution::LeastConnections], 'least connections')]
    public function closingTheGroupReleasesTheListenerAndWorkers(Distribution $distribution): void
    {
        $cluster = self::cluster($distribution);
        [$address, $opened] = timeout(sec(5), static function (Group $group) use ($cluster) {
            $before = get_resources('stream');
            $cluster->start($group);

            // Keep the streams alive so reference counting cannot close them for the supervisor.
            return [$cluster->address, array_diff_key(get_resources('stream'), $before)];
        });

        \assert($address !== null);
        Assert::null($cluster->address);
        Assert::notSame($opened, []);

        foreach ($opened as $stream) {
            Assert::false(\is_resource($stream));
        }
        $listener = listen($address->ip, $address->port);
        $listener->close();
    }

    #[DataSet(['bad', Distribution::ReusePort], 'unknown reply')]
    #[DataSet(["R\x00\x00", Distribution::ReusePort], 'port zero')]
    #[DataSet(["R\x00\x01", Distribution::RoundRobin], 'wrong port')]
    public function rejectsMalformedReadyMessages(string $message, Distribution $distribution): void
    {
        $code = <<<'PHP'
            $control = fopen('php://fd/3', 'r+');
            fgets($control);
            $reply = hex2bin($argv[1]);
            // The low byte of the port may arrive in a separate read.
            fwrite($control, substr($reply, 0, 2));
            usleep(50_000);
            fwrite($control, $reply[2]);
            sleep(10);
            PHP;
        $cluster = new Cluster(
            bind: new InetAddress('127.0.0.1', 0),
            command: [PHP_BINARY, '-r', $code, '--', bin2hex($message)],
            workers: 1,
            distribution: $distribution,
        );

        timeout(sec(5), static function (Group $group) use ($cluster) {
            $error = thrown(static fn() => $cluster->start($group));
            Assert::instanceOf($error, ClusterException::class);
            Assert::string($error->getMessage())->contains('Invalid readiness reply');
        });
    }

    public function failedBindAllowsRetryInTheSameGroup(): void
    {
        timeout(sec(5), static function (Group $group) {
            $listener = listen('127.0.0.1', 0);
            $address = $listener->address;
            \assert($address instanceof InetAddress);
            $cluster = self::cluster(Distribution::RoundRobin, address: $address);
            Assert::instanceOf(thrown(static fn() => $cluster->start($group)), ListenFailed::class);
            $listener->close();

            $cluster->start($group);
            Assert::equals($cluster->address, $address);
            $cluster->stop();
        });
    }

    public function failedLaunchClosesTheWorkersDescriptorsEvenWhenTheTraceRetainsThem(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        \assert($previous !== false);

        try {
            timeout(sec(5), static function (Group $group) {
                $cluster = new Cluster(
                    bind: new InetAddress('127.0.0.1', 0),
                    command: [PHP_BINARY, "invalid\0argument"],
                    workers: 1,
                );
                $before = get_resources('stream');
                $error = thrown(static fn() => $cluster->start($group));
                Assert::instanceOf($error, \ValueError::class);
                Assert::same(array_diff_key(get_resources('stream'), $before), []);
            });
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public function partialStartupFailureReleasesThePort(): void
    {
        timeout(sec(5), static function (Group $group) {
            $listener = listen('127.0.0.1', 0);
            $address = $listener->address;
            \assert($address instanceof InetAddress);
            $listener->close();
            $cluster = self::cluster(Distribution::RoundRobin, mode: 'fail', address: $address);

            Assert::instanceOf(thrown(static fn() => $cluster->start($group)), ClusterException::class);
            Assert::null($cluster->address);
            $again = listen($address->ip, $address->port);
            $again->close();
        });
    }

    public function cancelsStartupWithoutCancellingTheOwningGroup(): void
    {
        timeout(sec(5), static function (Group $group) {
            $listener = listen('127.0.0.1', 0);
            $address = $listener->address;
            \assert($address instanceof InetAddress);
            $listener->close();
            $cluster = self::cluster(Distribution::RoundRobin, mode: 'stall', address: $address);
            $start = static function () use ($cluster, $group, $address) {
                try {
                    $cluster->start($group);
                } finally {
                    // The caller must be able to rebind before the loop runs the supervisor again.
                    $again = listen($address->ip, $address->port);
                    $again->close();
                }
            };
            $error = thrown(static fn() => timeout(ms(100), $start));

            Assert::instanceOf($error, TimedOut::class);
            Assert::null($cluster->address);
            $cluster->stop();
        });
    }

    public function cancellingTheSupervisorWakesTheCallerDuringStartup(): void
    {
        timeout(sec(2), static function (Group $group) {
            $cluster = self::cluster(Distribution::RoundRobin, mode: 'stall');
            $group->task(static function () use ($group) {
                // Let the supervisor start before cancelling it while the owner waits for readiness.
                checkpoint();
                $group->cancelChildren();
            });

            $error = thrown(static fn() => $cluster->start($group));
            Assert::instanceOf($error, ClusterException::class);
            Assert::same($error->getMessage(), 'The cluster was cancelled during startup.');
            Assert::null($cluster->address);
        });
    }

    public function rejectsConcurrentStartup(): void
    {
        timeout(sec(5), static function (Group $group) {
            $cluster = self::cluster(Distribution::RoundRobin);
            $task = $group->task(static fn() => $cluster->start($group));
            checkpoint();

            Assert::instanceOf(thrown(static fn() => $cluster->start($group)), \LogicException::class);
            Assert::instanceOf(thrown($cluster->stop(...)), \LogicException::class);
            $task->await();
            $cluster->stop();
        });
    }

    public function cancellingBeforeTheSupervisorStartsAllowsRetry(): void
    {
        timeout(sec(5), static function (Group $group) {
            $cluster = self::cluster(Distribution::RoundRobin);
            $group->task($group->cancelChildren(...));
            Assert::instanceOf(thrown(static fn() => $cluster->start($group)), TaskCancelled::class);
            $cluster->start($group);
            $cluster->stop();
        });
    }

    public function aWorkerFailureDuringShutdownFailsTheGroup(): never
    {
        Expect::exception(ClusterException::class)->withMessage('Worker 0 exited with code 17.');
        timeout(sec(5), static function (Group $group) {
            $script = <<<'PHP'
                require $argv[1];
                $worker = Thesis\Cluster\Worker::connect();
                $listener = $worker->listen();
                $worker->ready();
                $worker->awaitStop();
                // The parent must release the port before asking the worker to drain.
                $address = $listener->address;
                Thesis\Net\listen($address->ip, $address->port)->close();
                // The transfer channel stays open until the worker exits. Only the control channel signals stop.
                if (Thesis\Async\timeoutOr(Thesis\Time\ms(50), $listener->accept(...), false) !== false) {
                    exit(18);
                }
                exit(17);
                PHP;
            $cluster = new Cluster(
                bind: new InetAddress('127.0.0.1', 0),
                command: [PHP_BINARY, '-r', $script, '--', \dirname(__DIR__, 3) . '/vendor/autoload.php'],
                workers: 1,
            );
            $cluster->start($group);
            $cluster->stop();
        });

        Assert::fail('A worker that fails to stop must fail the group.');
    }

    public function anUnexpectedCleanExitFailsTheGroup(): void
    {
        $cluster = self::cluster(Distribution::RoundRobin, mode: 'exit');
        $run = static function (Group $group) use ($cluster) {
            $cluster->start($group);
            $address = $cluster->address;
            \assert($address !== null);
            $socket = connect($address->ip, $address->port);
            $socket->write("GET /exit HTTP/1.1\r\nHost: example.org\r\n\r\n");
            $socket->read(1);
            new Async\Deferred()->await();
        };

        $error = thrown(static fn() => timeout(sec(5), $run));
        Assert::instanceOf($error, ClusterException::class);
        Assert::same($error->getMessage(), 'Worker 0 exited with code 0.');
        Assert::null($cluster->address);
    }

    private static function cluster(
        Distribution $distribution,
        string $mode = 'normal',
        InetAddress $address = new InetAddress('127.0.0.1', 0),
        bool $noDelay = true,
    ): Cluster {
        $code = 'require $argv[1]; Thesis\Cluster\TestWorker::run($argv[2]);';

        return new Cluster(
            bind: $address,
            command: [PHP_BINARY, '-r', $code, '--', \dirname(__DIR__, 3) . '/vendor/autoload.php', $mode],
            workers: 2,
            distribution: $distribution,
            noDelay: $noDelay,
        );
    }

    private static function awaitListenerShutdown(Cluster $cluster): void
    {
        while ($cluster->address !== null) {
            checkpoint();
        }
    }

    private static function request(Socket $socket): string
    {
        $socket->write("GET / HTTP/1.1\r\nHost: example.org\r\n\r\n");
        $response = new Buffer();
        $response->fillUntil($socket, "\r\n\r\n");
        $headers = $response->readUntil("\r\n\r\n");
        \assert($headers !== null);
        Assert::string($headers)->startsWith('HTTP/1.1 200 ');
        $response->fill($socket, 1);

        return $response->read(1);
    }
}
