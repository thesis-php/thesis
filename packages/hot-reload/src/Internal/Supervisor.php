<?php

declare(strict_types=1);

namespace Thesis\HotReload\Internal;

use Thesis\AsyncX\Channel;
use Thesis\AsyncX\Group;
use Thesis\Process;
use Thesis\Process\ProcessException;
use function Thesis\AsyncX\shield;
use function Thesis\AsyncX\timeoutOr;
use function Thesis\Io\stderr;
use function Thesis\Time\sec;

/**
 * @internal
 */
final class Supervisor
{
    private ?int $stopSignal = SIGTERM;

    /**
     * @param non-empty-list<string> $command
     * @param Channel<true> $reload
     */
    public function __construct(
        private readonly array $command,
        private readonly Channel $reload,
        private readonly Watcher $watcher,
    ) {}

    public function reload(): void
    {
        $this->reload->trySend(true);
    }

    public function stop(?int $signal): void
    {
        if (!$this->reload->isClosed) {
            $this->stopSignal = $signal;
            $this->reload->close();
        }
    }

    public function run(Group $group): void
    {
        $this->reload();
        $this->watcher->run($group);
        stderr()->write('Supervisor ' . getmypid() . " is listening for SIGHUP.\n");

        $worker = null;

        try {
            foreach ($this->reload as $_) {
                if ($worker !== null) {
                    self::stopWorker($worker, $this->stopSignal);
                    $worker = null;
                }
                if ($this->reload->isClosed) {
                    break;
                }

                // Include reloads requested while the previous worker was stopping.
                $this->reload->tryReceive();
                $this->watcher->refresh();

                try {
                    $worker = Process::start($group, $this->command);
                } catch (ProcessException $error) {
                    stderr()->write("Could not start the command. {$error->getMessage()}\n");

                    continue;
                }

                // Reporting the exit independently lets the same signal receiver survive every worker.
                $group->task(static function () use ($worker) {
                    $status = $worker->wait();
                    $result = $status->signal === null ? "code {$status->code}" : "signal {$status->signal}";
                    stderr()->write("Process {$worker->pid} exited with {$result}.\n");
                });
            }
        } finally {
            if ($worker !== null) {
                shield(fn() => self::stopWorker($worker, $this->stopSignal));
            }
        }
    }

    private static function stopWorker(Process $worker, ?int $signal): void
    {
        if ($signal !== null) {
            $worker->signal($signal);
        }
        if (timeoutOr(sec(3), $worker->wait(...)) === null) {
            $worker->signal(SIGKILL);
            $worker->wait();
        }
    }
}
