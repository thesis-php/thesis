<?php

declare(strict_types=1);

use Io\Poll\Context;
use Io\Poll\Event;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\StreamWatcher;
use Thesis\Http\Server;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Response;
use function Thesis\Async\async;
use function Thesis\Time\sec;

require __DIR__ . '/common.php';

$http = $argv[3] === 'http';
$policy = $argv[4];
check(!$raw || !$http);
[$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
$pid = pcntl_fork();
check($pid !== -1);

if ($pid === 0) {
    fclose($parent);
    pin(1);
    stream_set_blocking($child, false);
    Probe::$channel = $child;
    if ($policy === 'forced') {
        gc_disable();
    }
    if ($raw) {
        nativeServer();
    } else {
        async(serve(...));
        gc_collect_cycles();
        foreach ([
            Thesis\Async\Internal\Loop::class => ['sleepers'],
            Thesis\Async\Internal\Loop\Streams::class => ['persistent'],
            Thesis\Async\Internal\Task::class => ['owners', 'ordinary', 'services', 'jobs', 'bodies', 'stranded'],
            Thesis\Async\Internal\Children::class => ['owners', 'live', 'ordinary', 'services'],
            Thesis\Async\Internal\Suspension::class => ['loopFibers'],
            Thesis\Http\Server\Internal\SocketDeadlines::class => ['waiting'],
            Thesis\Http\Server\Internal\Listener::class => ['connections'],
        ] as $class => $keys) {
            foreach ($keys as $key) {
                if (property_exists($class, $key)) {
                    $field = new ReflectionProperty($class, $key);
                    if ($field->isStatic()) {
                        check($field->getValue() === []);
                    }
                }
            }
        }
    }
    exit(0);
}

fclose($child);
pin(2);
stream_set_timeout($parent, 60);
try {
    if (isset($argv[5])) {
        require __DIR__ . '/load.php';
    } else {
        client();
    }
} finally {
    fclose($parent);
    pcntl_waitpid($pid, $status);
    check(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
}

final class Probe
{
    public static mixed $channel;
    public static Deferred $stop;
    public static StreamWatcher $watch;
    private static array $events = [];
    private static int $runs = 0;
    private static float $gc = 0;

    public static function tick(): void
    {
        global $policy;
        $status = gc_status();
        if ($status['runs'] > self::$runs) {
            self::$events[] = [
                'until' => hrtime(true),
                'runs' => $status['runs'] - self::$runs,
                'us' => ($status['collector_time'] - self::$gc) * 1e6,
                'kind' => 'auto',
            ];
        }
        if ($policy === 'early' && $status['roots'] >= 4096) {
            $pass = collect();
            self::$events[] = ['until' => hrtime(true), 'kind' => 'early', 'runs' => 1] + $pass;
            $status = gc_status();
        }
        self::$runs = $status['runs'];
        self::$gc = $status['collector_time'];
    }

    public static int $requests = 0;
    public static int $appNs = 0;

    public static function send(mixed $message): void
    {
        $bytes = json_encode($message, JSON_THROW_ON_ERROR) . "\n";
        check(fwrite(self::$channel, $bytes) === strlen($bytes));
    }

    public static function ready(): void
    {
        if (self::sample()) {
            self::$watch->onReadable(self::ready(...));
        } else {
            self::$watch->close();
            self::$stop->complete(null);
        }
    }

    public static WeakReference $owner;

    private static function census(): array
    {
        $loop = new ReflectionClass(Thesis\Async\Internal\Loop::class);
        $idle = $loop->hasProperty('idleWorkers') ? count($loop->getProperty('idleWorkers')->getValue()) : null;
        $tasks = count(Thesis\Async\Internal\TASKS);
        $parked = $steps = $closures = 0;
        $owner = self::$owner->get();
        if (property_exists($owner,'workers')) {
            $storage = (new ReflectionProperty($owner, 'workers'))->getValue($owner)->get();
            foreach ($storage as $key) {
                if ($storage[$key] instanceof Fiber) {
                    ++$parked;
                } elseif ($storage[$key] instanceof Thesis\Async\Internal\Steps) {
                    ++$steps;
                } elseif ($storage[$key] instanceof Closure) {
                    ++$closures;
                }
            }
        }
        return compact('tasks','idle','parked','steps','closures');
    }

    public static function sample(): bool
    {
        $command = fread(self::$channel, 1);
        if ($command === '' || $command === 'q') {
            return false;
        }
        $forced = $command === 'g' ? collect() : null;
        $usage = getrusage();
        $cpu = ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000
            + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
        $gc = gc_status();
        self::$runs = $gc['runs'];
        self::$gc = $gc['collector_time'];
        self::send([
            'census' => self::census(),
            'events' => self::$events,
            'gc' => $gc['collector_time'] * 1e6,
            'runs' => $gc['runs'],
            'cycles' => $gc['collected'],
            'roots' => $gc['roots'],
            'threshold' => $gc['threshold'],
            'heap' => memory_get_usage(),
            'rss' => rss(),
            'cpu' => $cpu,
            'requests' => self::$requests,
            'app' => self::$appNs / 1000,
            'forced' => $forced,
        ]);

        self::$events = [];

        return true;
    }
}

function listenLocal(): mixed
{
    $server = stream_socket_server('tcp://127.0.0.1:0');
    stream_set_blocking($server, false);
    Probe::send(stream_socket_get_name($server, false));

    return $server;
}

function serve(Group $group): void
{
    global $http;
    Probe::$owner = WeakReference::create($group);
    Probe::$stop = new Deferred();
    Probe::$watch = new StreamWatcher(Probe::$channel, true);
    Probe::$watch->onReadable(Probe::ready(...));
    if ($http) {
        $load = isset($GLOBALS['argv'][5]);
        $server = new Server(
            config: new Config(endpoint: 0, maxConnections: 16_200, idleTimeout: sec(120), writeTimeout: sec(120)),
            handler: static function ($request) use ($load) {
                $start = hrtime(true);
                if ($load && $request->method === 'POST') {
                    check($request->body->readBytes() === 'ok');
                }
                $response = Response::text('ok');
                Probe::$appNs += hrtime(true) - $start;
                ++Probe::$requests;

                return $response;
            },
        );
        $server->start($group);
        Probe::send((string) $server->address);
        Probe::$stop->await();
        $server->stop();

        return;
    }
    $listener = listenLocal();
    $group->daemon(static function () use ($group, $listener) {
        $accept = new StreamWatcher($listener, true);
        while ($accept->readable()) {
            $socket = stream_socket_accept($listener, 0);
            stream_set_blocking($socket, false);
            $group->daemon(static fn() => echoConnection($socket));
        }
    });
    Probe::$stop->await();
}

function echoConnection(mixed $socket): void
{
    global $raw;
    $watch = $raw ? null : new StreamWatcher($socket, true);
    try {
        while (true) {
            if ($raw) {
                Fiber::suspend();
            } else {
                check($watch->readable());
            }
            $data = stream_socket_recvfrom($socket, 1);
            if ($data === '') {
                return;
            }
            check($data === 'x' && fwrite($socket, $data) === 1);
            ++Probe::$requests;
        }
    } finally {
        $watch?->close();
        fclose($socket);
    }
}

function nativeServer(): void
{
    $poll = new Context();
    $listener = listenLocal();
    $poll->add(new StreamPollHandle($listener), [Event::Read], -1);
    $poll->add(new StreamPollHandle(Probe::$channel), [Event::Read], -2);
    $jobs = [];
    while (true) {
        foreach ($poll->wait(null) as $entry) {
            $key = $entry->getData();
            if ($key === -2) {
                if (!Probe::sample()) {
                    return;
                }
            } elseif ($key === -1) {
                $socket = stream_socket_accept($listener, 0);
                stream_set_blocking($socket, false);
                $id = get_resource_id($socket);
                $poll->add(new StreamPollHandle($socket), [Event::Read, Event::EdgeTriggered], $id);
                $jobs[$id] = new Fiber(echoConnection(...));
                $jobs[$id]->start($socket);
            } else {
                $jobs[$key]->resume();
                if ($jobs[$key]->isTerminated()) {
                    unset($jobs[$key]);
                    if ($entry->isActive()) {
                        $entry->remove();
                    }
                }
            }
        }
    }
}

function receive(): mixed
{
    global $parent;
    $line = fgets($parent);
    check($line !== false);

    return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
}

function sample(string $command = 's'): array
{
    global $parent;
    check(fwrite($parent, $command) === 1);

    return receive();
}

function connectTo(string $address): mixed
{
    $socket = stream_socket_client('tcp://' . $address, timeout: 10);
    stream_set_timeout($socket, 15);

    return $socket;
}

function readReply(mixed $socket, bool $http): void
{
    if (!$http) {
        check(fread($socket, 1) === 'x');

        return;
    }
    check(fgets($socket) === "HTTP/1.1 200 OK\r\n");
    $length = false;
    while (($line = fgets($socket)) !== "\r\n") {
        check($line !== false);
        $length = $length || strtolower($line) === "content-length: 2\r\n";
    }
    check($length && fread($socket, 2) === 'ok');
}

function client(): void
{
    global $parent, $http, $policy, $count, $argv;
    $address = receive();
    $request = $http ? "GET / HTTP/1.1\r\nHost: localhost\r\n\r\n" : 'x';
    $sockets = [];
    $warm = connectTo($address);
    for ($i = 0; $i < 16; ++$i) {
        check(fwrite($warm, $request) === strlen($request));
        readReply($warm, $http);
    }
    fclose($warm);
    usleep(3000);
    $last = sample('g');
    $base = $last;
    $probe = $policy === 'forced';
    $series = [
        ['open', $count, 1],
        ['idle', 0, 1],
        ['one', 1, 1],
        ['repeat', 512, 1],
        ['busy', 8192, 64],
        ['sweep', $count, 32],
        ['again', $count, 32],
        ['new', 1, 1],
        ['grow', min(1000, 16_100 - $count), 1],
    ];
    foreach ($series as [$phase, $total, $width]) {
        $latencies = [];
        $slow = [];
        $start = hrtime(true);
        if ($phase === 'idle') {
            usleep(100_000);
        }
        for ($i = 0; $i < $total; $i += $width) {
            $batch = [];
            $times = [];
            for ($j = $i; $j < min($i + $width, $total); ++$j) {
                $times[] = hrtime(true);
                if (in_array($phase, ['open', 'new', 'grow'], true)) {
                    $socket = $sockets[] = connectTo($address);
                } else {
                    $socket = $sockets[$phase === 'repeat' ? 0 : $j % min($phase === 'busy' ? 64 : $count, $count)];
                }
                check(fwrite($socket, $request) === strlen($request));
                $batch[] = $socket;
            }
            foreach ($batch as $index => $socket) {
                readReply($socket, $http);
                $finish = hrtime(true);
                $latencies[] = $latency = ($finish - $times[$index]) / 1000;
                if ($latency >= 1000) {
                    $slow[] = [$times[$index], $finish];
                }
            }
        }
        $elapsed = hrtime(true) - $start;
        usleep(2000);
        $end = sample();
        check($end['requests'] - $last['requests'] === $total);
        $delta = [];
        foreach (['gc', 'runs', 'cycles', 'cpu', 'app'] as $name) {
            $delta[$name] = $end[$name] - $last[$name];
        }
        $last = $probe ? sample('g') : $end;
        $events = $end['events'];
        foreach ($events as &$event) {
            $overlap = 0;
            foreach ($slow as [$begin, $finish]) {
                if ($begin < $event['until'] && $finish > $event['until'] - $event['us'] * 1000) {
                    $overlap = max($overlap, ($finish - $begin) / 1000);
                }
            }
            $event['overlap'] = $overlap;
        }
        unset($event);
        sort($latencies);
        emit([
            'census' => $end['census'], 'type' => $argv[3], 'policy' => $policy, 'phase' => $phase,
            'size' => $total, 'rps' => 1e9 * $total / $elapsed,
            'median' => $latencies[(int) floor($total / 2)] ?? 0,
            'p99' => $latencies[(int) ceil(0.99 * $total) - 1] ?? 0,
            'max' => $latencies[$total - 1] ?? 0,
            'heap' => $end['heap'] - $base['heap'], 'rss' => $end['rss'] - $base['rss'],
            'roots' => $end['roots'], 'threshold' => $end['threshold'],
            'forced' => $last['forced'], 'events' => $events,
        ] + $delta);
    }
    check(fwrite($parent, 'q') === 1);
    foreach ($sockets as $socket) {
        fclose($socket);
    }
}
