<?php

declare(strict_types=1);

namespace Thesis\HotReload\Internal;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Channel;
use Thesis\Async\Group;
use Thesis\Io\Stream;
use function Thesis\Async\async;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Async\queue;
use function Thesis\Async\timeout;
use function Thesis\Async\virtualTime;
use function Thesis\exceptionally;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
final class SupervisorTest
{
    public function killsAnUnsignalledWorkerAfterThreeSeconds(): void
    {
        $output = exceptionally(static fn() => tmpfile());
        $log = new Stream($output);
        /** @var Channel<true> */
        $reload = new Channel(1);
        $ready = exceptionally(static fn() => tempnam(sys_get_temp_dir(), 'ready-'));
        $script = 'file_put_contents($argv[1], (string) getmypid()); sleep(20);';
        $supervisor = new Supervisor([PHP_BINARY, '-r', $script, '--', $ready], $reload, new NullWatcher(), $log);

        try {
            async(static function (Group $group) use ($ready, $supervisor) {
                $task = $group->task(static function () use ($supervisor, $group, $ready) {
                    $supervisor->run($group);
                    $pid = (int) file_get_contents($ready);
                    Assert::true($pid > 0);
                    Assert::false(posix_kill($pid, 0));
                });
                timeout(sec(2), static function () use ($ready) {
                    while (file_get_contents($ready) === '') {
                        delay(ms(5));
                    }
                });
                virtualTime(static function () use ($supervisor, $task) {
                    $start = now();
                    $supervisor->stop(null);
                    $task->await();
                    Assert::equals(now()->sub($start), sec(3));
                });
            });
            rewind($output);
            Assert::string((string) stream_get_contents($output))->contains('exited with signal ' . SIGKILL . '.');
        } finally {
            $log->close();
            @unlink($ready);
        }
    }

    public function stopsTheWorkerWhenTheReloadChannelFails(): void
    {
        $file = exceptionally(static fn() => tempnam(sys_get_temp_dir(), 'worker-'));
        $output = exceptionally(static fn() => tmpfile());
        $log = new Stream($output);
        /** @var Channel<true> */
        $reload = new Channel(1);
        $script = <<<'WORKER'
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, static function () use ($argv) {
                file_put_contents($argv[1], 'stopped');
                exit(0);
            });
            file_put_contents($argv[1], 'ready');
            sleep(20);
            WORKER;
        $supervisor = new Supervisor([PHP_BINARY, '-r', $script, '--', $file], $reload, new NullWatcher(), $log);
        $error = new \RuntimeException('Reload failed.');

        try {
            async(static function (Group $group) use ($file, $supervisor, $reload, $error) {
                $task = $group->task($supervisor->run(...));
                timeout(sec(2), static function () use ($file) {
                    while (file_get_contents($file) !== 'ready') {
                        delay(ms(5));
                    }
                });
                $reload->close($error);

                try {
                    $task->await();
                    Assert::fail('Expected the channel failure.');
                } catch (\RuntimeException $caught) {
                    Assert::same($caught, $error);
                }
            });
            Assert::same(file_get_contents($file), 'stopped');
        } finally {
            $log->close();
            @unlink($file);
        }
    }

    public function restartsTheWorkerAndForwardsTheFirstStopSignal(): void
    {
        $file = exceptionally(static fn() => tempnam(sys_get_temp_dir(), 'worker-'));
        $output = exceptionally(static fn() => tmpfile());
        $script = 'file_put_contents($argv[1], getmypid() . "\n", FILE_APPEND); sleep(20);';
        /** @var Channel<true> */
        $reload = new Channel(1);
        $watcher = new class implements Watcher {
            public int $runs = 0;

            public int $refreshes = 0;

            public function run(Group $group): void
            {
                ++$this->runs;
            }

            public function refresh(): void
            {
                ++$this->refreshes;
            }
        };
        $log = new Stream($output);
        $supervisor = new Supervisor([PHP_BINARY, '-r', $script, '--', $file], $reload, $watcher, $log);

        $supervisor->reload();
        Assert::same($reload->tryReceive(), true);

        try {
            timeout(sec(3), static function (Group $group) use ($file, $supervisor) {
                $group->task($supervisor->run(...));

                foreach ([1, 2] as $count) {
                    do {
                        delay(ms(5));
                        $pids = exceptionally(static fn() => file($file, FILE_IGNORE_NEW_LINES));
                    } while (\count($pids) < $count);

                    if ($count === 1) {
                        $supervisor->reload();
                        queue($supervisor->reload(...));
                    }
                }

                $supervisor->stop(SIGUSR1);
                $supervisor->stop(SIGTERM);
            });

            Assert::same($watcher->runs, 1);
            Assert::same($watcher->refreshes, 2);
            $pids = exceptionally(static fn() => file($file, FILE_IGNORE_NEW_LINES));
            \assert(isset($pids[0], $pids[1]));
            [$first, $second] = $pids;
            rewind($output);
            Assert::same(stream_get_contents($output), \sprintf(
                "Supervisor %d is listening for SIGHUP.\nProcess %s exited with signal %d.\nProcess %s exited with signal %d.\n",
                getmypid(),
                $first,
                SIGTERM,
                $second,
                SIGUSR1,
            ));
        } finally {
            $log->close();
            @unlink($file);
        }
    }
}
