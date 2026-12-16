<?php

declare(strict_types=1);

namespace Thesis;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Channel;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Io\Stream;
use Thesis\Process\Exited;
use Thesis\Process\ProcessException;
use Thesis\Process\Signaled;
use function Thesis\Async\async;
use function Thesis\Async\checkpoint;
use function Thesis\Async\timeout;
use function Thesis\Async\timeoutOr;
use function Thesis\Process\thrown;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
final class ProcessTest
{
    public function passesASocketToTheWorkerAlongsideItsArgumentsDirectoryAndEnvironment(): void
    {
        $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));
        $ipc = new Stream($pair[0]);
        $child = $pair[1];
        $script = <<<'PHP_WORKER'
            $ipc = fopen('php://fd/3', 'r+');
            if (fgets($ipc) !== "ping\n") {
                exit(1);
            }
            fwrite($ipc, "!");
            exit(getcwd() === $argv[1] && getenv('WORKER_LABEL') === $argv[2] && getenv('EMPTY') === '' ? 0 : 2);
            PHP_WORKER;

        async(static function (Group $group) use ($ipc, $child, $script) {
            $worker = Process::start(
                group: $group,
                command: [PHP_BINARY, '-r', $script, '--', __DIR__, 'a b;$HOME'],
                descriptors: [3 => $child],
                cwd: __DIR__,
                env: ['WORKER_LABEL' => 'a b;$HOME', 'EMPTY' => ''],
            );
            fclose($child);
            $ipc->write("ping\n");

            Assert::same($ipc->read(1), '!');
            Assert::equals($worker->awaitExit(), new Exited(0));
        });
    }

    public function inheritsStandardStreamsByDefault(): void
    {
        $expected = [];

        foreach ([STDIN, STDOUT, STDERR] as $stream) {
            $stat = fstat($stream);
            \assert(\is_array($stat));
            $expected[] = [$stat['dev'], $stat['ino']];
        }
        $script = <<<'PHP_WORKER'
            $streams = [];
            foreach ([STDIN, STDOUT, STDERR] as $stream) {
                $stat = fstat($stream);
                $streams[] = [$stat['dev'], $stat['ino']];
            }
            exit(json_encode($streams) === $argv[1] ? 0 : 1);
            PHP_WORKER;

        async(static function (Group $group) use ($script, $expected) {
            $command = [PHP_BINARY, '-r', $script, '--', json_encode($expected, JSON_THROW_ON_ERROR)];
            Assert::equals(Process::start($group, $command)->awaitExit(), new Exited(0));
        });
    }

    public function aWorkerSeesIpcEofWhileItsSiblingIsStillRunning(): void
    {
        $pair = stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));
        [$parent, $child] = $pair;
        $script = <<<'PHP_WORKER'
            $ipc = fopen('php://fd/8', 'r+');
            exit(stream_get_contents($ipc) === 'request' ? 0 : 1);
            PHP_WORKER;

        async(static function (Group $group) use ($parent, $child, $script) {
            $worker = Process::start($group, [PHP_BINARY, '-r', $script], [8 => $child]);
            fclose($child);
            $sibling = Process::start($group, [PHP_BINARY, '-r', 'sleep(30);']);
            $ipc = new Stream($parent);
            $ipc->write('request');
            $ipc->close();

            Assert::equals(timeoutOr(sec(2), $worker->awaitExit(...)), new Exited(0));
            $sibling->signal(SIGTERM);
            Assert::equals($sibling->awaitExit(), new Signaled(SIGTERM));
        });
    }

    public function mapsSparseDescriptorNumbersToTheRequestedStreams(): void
    {
        $files = [];

        foreach ([8, 12, 13] as $fd) {
            $file = tmpfile();
            \assert(\is_resource($file));
            fwrite($file, (string) $fd);
            rewind($file);
            $files[$fd] = $file;
        }
        $script = <<<'PHP_WORKER'
            foreach ([8, 12, 13] as $fd) {
                if (file_get_contents("php://fd/{$fd}") !== (string) $fd) {
                    exit(1);
                }
            }
            PHP_WORKER;

        async(static function (Group $group) use ($script, $files) {
            Assert::equals(Process::start($group, [PHP_BINARY, '-r', $script], $files)->awaitExit(), new Exited(0));
        });
    }

    public function collectsTheExitStatusOfEveryWorker(): void
    {
        async(static function (Group $group) {
            $workers = [];
            $gates = [];

            for ($i = 0; $i < 12; ++$i) {
                $pair = stream_socket_pair(
                    domain: STREAM_PF_UNIX,
                    type: STREAM_SOCK_STREAM,
                    protocol: STREAM_IPPROTO_IP,
                );
                \assert(\is_array($pair) && isset($pair[0], $pair[1]));
                $gates[] = new Stream($pair[0]);
                $command = [PHP_BINARY, '-r', "pcntl_alarm(5); fgetc(STDIN); exit({$i});"];
                $workers[$i] = Process::start($group, $command, [0 => $pair[1]]);
                fclose($pair[1]);
            }

            if (!pcntl_sigprocmask(SIG_BLOCK, [SIGCHLD], $previous)) {
                Assert::fail('Could not block SIGCHLD.');
            }

            /** @var list<int> $previous */
            try {
                foreach ($gates as $gate) {
                    $gate->write('!');
                    $gate->close();
                }

                // Leave every status available to the watcher while all exits share one pending SIGCHLD.
                foreach ($workers as $worker) {
                    Assert::true(pcntl_waitid(P_PID, $worker->pid, $info, WEXITED | WNOWAIT));
                }
            } finally {
                pcntl_sigprocmask(SIG_SETMASK, $previous);
            }

            foreach (array_reverse($workers, preserve_keys: true) as $code => $worker) {
                $status = $worker->awaitExit();
                Assert::equals($status, new Exited($code));
                Assert::same($worker->awaitExit(), $status);
            }
        });
    }

    public function reportsAStatusTakenByAnotherWaitWhileAPeerIsRunning(): void
    {
        async(static function (Group $group) {
            Process::start($group, [PHP_BINARY, '-r', 'sleep(30);']);
            $worker = Process::start($group, [PHP_BINARY, '-r', 'sleep(30);']);
            $worker->signal(SIGTERM);
            Assert::same(pcntl_waitpid($worker->pid, $status), $worker->pid);

            $error = thrown(static fn() => timeoutOr(sec(2), $worker->awaitExit(...)));
            Assert::instanceOf($error, ProcessException::class);
        });
    }

    public function leavesUnmanagedChildStatusesForTheirOwner(): void
    {
        $child = proc_open([PHP_BINARY, '-r', 'fgetc(STDIN); exit(42);'], [0 => ['pipe', 'r']], $pipes);
        \assert(\is_resource($child) && isset($pipes[0]));
        $pid = proc_get_status($child)['pid'];
        fclose($pipes[0]);
        Assert::true(pcntl_waitid(P_PID, $pid, $info, WEXITED | WNOWAIT));

        try {
            async(static function (Group $group) {
                $worker = Process::start($group, [PHP_BINARY, '-r', 'sleep(30);']);
                $worker->signal(SIGTERM);
                Assert::equals(timeoutOr(sec(2), $worker->awaitExit(...)), new Signaled(SIGTERM));
            });
        } finally {
            $code = proc_close($child);
        }
        Assert::same($code, 42);
    }

    public function concurrentWaitersReceiveTheSameStatusWhileAPeerIsRunning(): void
    {
        async(static function (Group $group) {
            $peer = Process::start($group, [PHP_BINARY, '-r', 'sleep(30);']);
            $worker = Process::start($group, [PHP_BINARY, '-r', 'sleep(30);']);
            $first = $group->task($worker->awaitExit(...));
            $second = $group->task($worker->awaitExit(...));
            checkpoint();

            $worker->signal(SIGTERM);
            $status = $first->await();
            Assert::equals($status, new Signaled(SIGTERM));
            Assert::same($second->await(), $status);
            Assert::null(timeoutOr(ms(5), $peer->awaitExit(...)));
        });
    }

    public function closingAnInnerGroupReapsOnlyItsOwnWorkers(): void
    {
        async(static function (Group $outer) {
            [$killed, $survivor] = async(static function (Group $inner) use ($outer) {
                $innerWorker = Process::start($inner, [PHP_BINARY, '-r', 'sleep(30);']);
                $outerWorker = Process::start($outer, [PHP_BINARY, '-r', 'sleep(30);']);
                $outerWorker->signal(SIGTERM);
                Assert::equals($outerWorker->awaitExit(), new Signaled(SIGTERM));

                $survivor = Process::start($outer, [PHP_BINARY, '-r', 'sleep(30);']);

                return [$innerWorker, $survivor];
            });

            Assert::equals($killed->awaitExit(), new Signaled(SIGKILL));
            $survivor->signal(SIGTERM);
            Assert::equals($survivor->awaitExit(), new Signaled(SIGTERM));
        });
    }

    public function distinguishesExit143FromSigterm(): void
    {
        async(static function (Group $group) {
            $exited = Process::start($group, [PHP_BINARY, '-r', 'exit(143);']);
            $signaled = Process::start($group, [PHP_BINARY, '-r', 'sleep(30);']);
            $signaled->signal(SIGTERM);

            Assert::equals($signaled->awaitExit(), new Signaled(SIGTERM));
            Assert::equals($exited->awaitExit(), new Exited(143));
        });
    }

    public function cancellingOneWaitLeavesTheWorkerAndOtherWaitersAlive(): void
    {
        async(static function (Group $group) {
            $worker = Process::start($group, [PHP_BINARY, '-r', 'sleep(30);']);
            $other = $group->task($worker->awaitExit(...));

            Assert::null(timeoutOr(ms(5), $worker->awaitExit(...)));
            Assert::false($other->isDone);
            $worker->signal(SIGTERM);
            Assert::equals($other->await(), new Signaled(SIGTERM));
        });
    }

    public function startingInACancelledGroupThrows(): void
    {
        Expect::exception(TaskCancelled::class);

        async(static function (Group $group) {
            /** @var Channel<Group> */
            $owners = new Channel(capacity: 0);
            $task = $group->task(static function (Group $owner) use ($owners) {
                $owners->send($owner);
                $owners->receive();
            });
            $owner = $owners->receive();
            $task->cancel();
            Process::start($owner, [PHP_BINARY, '-r', 'sleep(30);']);
        });
    }

    public function groupClosingBeforeTheDaemonStartsWakesTheStarter(): void
    {
        Expect::exception(TaskCancelled::class);

        timeout(sec(2), static function (Group $root) {
            /** @var Deferred<Group> */
            $ready = new Deferred();
            /** @var Deferred<null> */
            $finish = new Deferred();
            $root->task(static function (Group $owner) use ($ready, $finish) {
                $ready->complete($owner);
                $finish->await();
            });

            $owner = $ready->await();
            // Queue group shutdown ahead of the daemon that start() is about to schedule.
            $finish->complete(null);
            Process::start($owner, [PHP_BINARY, '-r', 'sleep(30);']);
        });
    }

    public function restoresTheSignalHandlerWhileTheGroupIsIdle(): void
    {
        $previous = pcntl_signal_get_handler(SIGCHLD);
        $handler = static function () {};
        pcntl_signal(SIGCHLD, $handler);

        try {
            async(static function (Group $group) use ($handler) {
                $error = thrown(static fn() => Process::start($group, [PHP_BINARY, "arg\0tail"]));
                Assert::instanceOf($error, \ValueError::class);
                checkpoint();
                Assert::same(pcntl_signal_get_handler(SIGCHLD), $handler);

                for ($i = 0; $i < 2; ++$i) {
                    $worker = Process::start($group, [PHP_BINARY, '-r', 'exit(7);']);
                    Assert::equals($worker->awaitExit(), new Exited(7));
                    checkpoint();
                    Assert::same(pcntl_signal_get_handler(SIGCHLD), $handler);
                }
            });
        } finally {
            pcntl_signal(SIGCHLD, $previous);
        }
    }

    public function aFailedStartLeavesTheGroupUsable(): void
    {
        async(static function (Group $group) {
            $memory = fopen('php://memory', 'w+');
            \assert(\is_resource($memory));
            $command = [PHP_BINARY, '-r', 'exit(0);'];
            $error = thrown(static fn() => Process::start($group, $command, [3 => $memory]));
            Assert::instanceOf($error, \ValueError::class);

            $error = thrown(static fn() => Process::start($group, [PHP_BINARY, "arg\0tail"]));
            Assert::instanceOf($error, \ValueError::class);

            $worker = Process::start($group, [PHP_BINARY, '-r', 'exit(0);']);
            Assert::equals($worker->awaitExit(), new Exited(0));
            $worker->signal(SIGKILL);
            Assert::equals($worker->awaitExit(), new Exited(0));
        });
    }

    public function groupKillsAndReapsItsLiveWorkerBeforeReturning(): void
    {
        $worker = async(static fn(Group $group) => Process::start($group, [PHP_BINARY, '-r', 'sleep(30);']));

        Assert::equals($worker->awaitExit(), new Signaled(SIGKILL));
        Assert::same(pcntl_waitpid($worker->pid, $status, WNOHANG), -1);
        Assert::same(pcntl_get_last_error(), PCNTL_ECHILD);
    }
}
