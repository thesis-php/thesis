<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\TimedOut;
use Thesis\Io\Stream;
use Thesis\Process;
use function Thesis\Async\delay;
use function Thesis\Async\timeout;
use function Thesis\Cache\Local\Tests\thrown;
use function Thesis\exceptionally;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
final class SharedMemoryProcessTest
{
    private const string WORKER = <<<'PHP'
        use function Thesis\exceptionally;

        require './vendor/autoload.php';
        $key = (int) $argv[1];
        $cache = Thesis\Cache\SharedMemory::open($key);
        $pipe = new Thesis\Io\Stream(exceptionally(static fn() => fopen('php://fd/3', 'r+')));
        $wait = static function (string $ready) use ($pipe) {
            $pipe->write($ready);
            if ($pipe->read(1) !== '!') {
                exit(1);
            }
        };

        if ($argv[2] === 'take') {
            $wait('T');
            $pipe->write($cache->take('item', '-'));
            exit(0);
        }

        if ($argv[2] === 'lock') {
            $semaphore = exceptionally(static fn() => sem_get($key * 16, permissions: 0o600));
            exceptionally(static fn() => sem_acquire($semaphore, non_blocking: true));
            $wait('L');
            exit(1);
        }

        $value = $cache->getOrCompute('item', static function () use ($wait, $cache) {
            $wait('C');

            return $cache->get('source');
        });
        exit($value === 'from parent' ? 0 : 1);
        PHP;

    public static function onlyOneProcessTakesTheValue(): void
    {
        self::run('take', static function (SharedMemory $cache, Process $child, Stream $pipe) {
            $cache->set('item', 'v');
            $pipe->write('!');
            $values = [$cache->take('item', '-'), $pipe->read(1)];
            sort($values);

            Assert::same($values, ['-', 'v']);
            Assert::same($child->awaitExit()->code, 0);
            Assert::null($cache->get('item'));
        });
    }

    public static function concurrentProcessesShareOneLoad(): void
    {
        self::run('load', static function (SharedMemory $cache, Process $child, Stream $pipe, Group $group) {
            $cache->set('source', 'from parent');
            Assert::null($cache->get('item'));
            $reader = $group->task(static fn() => $cache->getOrCompute('item', static fn() => 'duplicate'));
            delay(ms(10));
            Assert::false($reader->isDone);
            $pipe->write('!');
            Assert::same($reader->await(), 'from parent');
            Assert::same($child->awaitExit()->code, 0);
            Assert::same($cache->get('item'), 'from parent');
        });
    }

    public static function aDeleteInAnotherProcessInvalidatesTheLoad(): void
    {
        self::run('load', static function (SharedMemory $cache, Process $child, Stream $pipe) {
            $cache->set('source', 'from parent');
            $cache->delete('item');
            $pipe->write('!');
            Assert::same($child->awaitExit()->code, 0);
            Assert::null($cache->get('item'));
        });
    }

    public static function aKilledLoaderLosesItsReservation(): void
    {
        self::run('kill', static function (SharedMemory $cache, Process $child) {
            $child->signal(SIGKILL);
            Assert::same($child->awaitExit()->signal, SIGKILL);
            Assert::same($cache->getOrCompute('item', static fn() => 'retry'), 'retry');
        });
    }

    public static function waitingForASemaphoreCanBeCancelledAndTheKernelReleasesItOnDeath(): void
    {
        self::run('lock', static function (SharedMemory $cache, Process $child) {
            $error = thrown(static fn() => timeout(ms(10), static fn() => $cache->set('item', 'cancelled')));
            Assert::instanceOf($error, TimedOut::class);
            $child->signal(SIGKILL);
            Assert::same($child->awaitExit()->signal, SIGKILL);
            Assert::null($cache->get('item'));
            $cache->set('item', 'after');
            Assert::same($cache->get('item'), 'after');
        });
    }

    /**
     * @param callable(SharedMemory, Process, Stream, Group): void $test
     */
    private static function run(string $mode, callable $test): void
    {
        $key = random_int(1, 0x07_FF_FF_FF);
        $lease = $mode === 'kill' ? ms(50) : sec(10);
        $cache = SharedMemory::create($key, size: 65_600, lease: $lease);

        try {
            timeout(sec(5), static function (Group $group) use ($key, $cache, $test, $mode) {
                $pair = exceptionally(static fn() => stream_socket_pair(
                    domain: STREAM_PF_UNIX,
                    type: STREAM_SOCK_STREAM,
                    protocol: 0,
                ));
                \assert(isset($pair[0], $pair[1]));
                [$parent, $child] = $pair;
                $pipe = new Stream($parent);

                try {
                    $worker = Process::start(
                        group: $group,
                        command: [PHP_BINARY, '-r', self::WORKER, '--', (string) $key, $mode],
                        descriptors: [3 => $child],
                    );
                } finally {
                    @fclose($child);
                }

                Assert::same($pipe->read(1), match ($mode) {
                    'lock' => 'L',
                    'take' => 'T',
                    default => 'C',
                });
                $test($cache, $worker, $pipe, $group);
            });
        } finally {
            $cache->destroy();
        }
    }
}
