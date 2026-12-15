<?php

declare(strict_types=1);

namespace Thesis;

use Thesis\Async\Cancelled;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\Service;
use Thesis\Async\Task;
use Thesis\Async\TaskCancelled;
use Thesis\Cluster\ClusterException;
use Thesis\Cluster\Distribution;
use Thesis\Cluster\Internal\Child;
use Thesis\Cluster\Internal\ConnectionCounts;
use Thesis\Net\InetAddress;
use Thesis\Net\Server;
use Thesis\Net\SocketChannel;
use function Thesis\Async\async;
use function Thesis\Async\checkpoint;
use function Thesis\Async\shield;
use function Thesis\Net\listen;

/**
 * A TCP server spread across worker processes on this host.
 *
 * @api
 */
final class Cluster implements Service
{
    /**
     * The bound address while all workers are ready.
     */
    public private(set) ?InetAddress $address = null;

    /**
     * @var ?Task<void>
     */
    private ?Task $task = null;

    /**
     * @var ?Deferred<null>
     */
    private ?Deferred $ready = null;

    /**
     * @var Deferred<null>
     */
    private readonly Deferred $stop;

    /**
     * @param InetAddress $bind TCP address to bind, with port zero to let the OS choose
     * @param non-empty-list<string> $command worker executable followed by its arguments
     * @param positive-int $workers number of worker processes
     * @param positive-int $backlog maximum number of pending connections per listening socket
     * @param bool $noDelay disables Nagle's algorithm on accepted sockets
     * @param bool $pinWorkers assign each worker a distinct CPU from the parent's allowed set
     */
    public function __construct(
        private readonly InetAddress $bind,
        private readonly array $command,
        private readonly int $workers,
        private readonly Distribution $distribution = Distribution::RoundRobin,
        private readonly int $backlog = 511,
        private readonly bool $noDelay = true,
        private readonly bool $pinWorkers = false,
    ) {
        $this->stop = new Deferred();
    }

    /**
     * Starts the worker commands and waits for every application to report readiness.
     * A failed or cancelled start releases all workers before returning control to the caller.
     * After startup an unexpected worker exit fails the owning group.
     *
     * @throws \Throwable if binding, spawning or starting a worker fails
     */
    public function start(Group $group): void
    {
        if ($this->task !== null) {
            throw new \LogicException('The cluster has already started.');
        }

        $this->task = $group->daemon($this->supervise(...), label: 'TCP cluster');

        try {
            // A group can cancel a daemon before it creates the startup notification.
            while ($this->ready === null && !$this->task->isDone) {
                checkpoint();
            }

            $ready = $this->ready;

            if ($ready !== null) {
                $ready->await();
            } else {
                $this->task->await();
            }
        } catch (\Throwable $error) {
            $this->task->cancel();

            try {
                shield($this->task->await(...));
            } catch (\Throwable) {
                // Preserve the startup error after the supervisor has reaped the children.
            }
            $this->task = null;
            $this->ready = null;

            throw $error;
        }
    }

    /**
     * Stops accepting new connections and waits for the worker applications to exit.
     * Call from outside the cluster after start() returns.
     */
    public function stop(): void
    {
        if ($this->task === null) {
            return;
        }

        if (!$this->stop->isDone) {
            if ($this->address === null && !$this->task->isDone) {
                throw new \LogicException('The cluster is still starting.');
            }

            $this->stop->complete(null);
        }

        $this->task->await();
    }

    private function supervise(): void
    {
        /** @var Deferred<null> */
        $ready = $this->ready = new Deferred();

        try {
            // Keep a failed start recoverable in the caller's group. The inner group owns all processes.
            async($this->run(...), label: 'TCP workers');
        } catch (Cancelled) {
            if (!$ready->isDone) {
                $ready->fail(new ClusterException('The cluster was cancelled during startup.'));
            }
        } catch (\Throwable $error) {
            if ($ready->isDone) {
                throw $error;
            }
            $ready->fail($error);
        } finally {
            $this->address = null;
        }
    }

    private function run(Group $group): void
    {
        $cpus = $this->pinWorkers ? $this->cpus() : [];
        $address = $this->bind;
        $server = null;
        $children = [];
        $channels = [];
        $exits = [];

        try {
            if ($this->distribution !== Distribution::ReusePort) {
                $server = listen($address->ip, $address->port, $this->backlog, noDelay: $this->noDelay);
                $address = $server->address;
                \assert($address instanceof InetAddress);
            }

            for ($index = 0; $index < $this->workers; ++$index) {
                $child = Child::launch($group, $this->command, $this->distribution, $cpus[$index] ?? null);
                $children[] = $child;
                $exits[] = $group->task(fn() => $this->watch($child->process, $index), label: "Worker {$index}");

                if ($child->channel !== null) {
                    $channels[] = $child->channel;
                }
                // When sharing port zero, the first worker chooses the port for the rest.
                $address = $child->start($index, $address, $this->backlog, $this->noDelay);
            }

            $dispatcher = null;

            if ($server !== null) {
                \assert($channels !== []);
                $dispatcher = $group->daemon(function (Group $acceptors) use ($server, $channels, $children) {
                    $counts = null;

                    if ($this->distribution === Distribution::LeastConnections) {
                        $counts = new ConnectionCounts(\count($channels));

                        foreach ($children as $index => $child) {
                            $acceptors->daemon(static fn() => $counts->receive($index, $child->control));
                        }
                    }

                    self::dispatch($server, $channels, $counts);
                }, label: 'TCP acceptor');
            }

            \assert($this->ready !== null);
            $this->address = $address;
            $this->ready->complete(null);
            $this->stop->await();
            $this->address = null;
            $server?->close();
            $dispatcher?->cancel();

            try {
                $dispatcher?->await();
            } catch (TaskCancelled) {
                // A handoff may be waiting for a worker with a full queue.
            }

            foreach ($children as $child) {
                $child->requestStop();
            }

            foreach ($exits as $exit) {
                $exit->await();
            }
        } finally {
            $server?->close();

            foreach ($children as $child) {
                $child->close();
            }
        }
    }

    /**
     * @return list<int>
     */
    private function cpus(): array
    {
        if (!\function_exists('pcntl_getcpuaffinity') || !\function_exists('pcntl_setcpuaffinity')) {
            throw new ClusterException('CPU affinity is unavailable.');
        }

        try {
            /** @var list<int> */
            $cpus = exceptionally(static fn() => pcntl_getcpuaffinity());
        } catch (\ErrorException $error) {
            throw new ClusterException($error->getMessage(), previous: $error);
        }

        if (\count($cpus) < $this->workers) {
            throw new ClusterException('Pinning needs one available CPU per worker.');
        }

        return $cpus;
    }

    private function watch(Process $process, int $index): void
    {
        $status = $process->awaitExit();

        if ($this->stop->isDone && $status->code === 0) {
            return;
        }

        $reason = $status->signal === null ? "code {$status->code}" : "signal {$status->signal}";

        throw new ClusterException("Worker {$index} exited with {$reason}.");
    }

    /**
     * @param non-empty-list<SocketChannel> $channels
     */
    private static function dispatch(Server $server, array $channels, ?ConnectionCounts $counts): void
    {
        while (true) {
            foreach ($channels as $channel) {
                $client = $server->accept();

                if ($client === null) {
                    return;
                }

                try {
                    if ($counts !== null) {
                        $index = $counts->assign();
                        \assert(isset($channels[$index]));
                        $channel = $channels[$index];
                    }

                    $channel->send($client);
                } finally {
                    $client->close();
                }
            }
        }
    }

    private function __clone() {}
}
