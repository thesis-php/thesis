<?php

declare(strict_types=1);

namespace Thesis\Amqp;

use Thesis\Amqp\Internal\Connection;
use Thesis\Async\Cancelled;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\Mutex;
use Thesis\Async\Service;
use Thesis\Async\Task;
use Thesis\Async\TaskCancelled;
use Thesis\Async\TimedOut;
use Thesis\Io\IoException;
use Time\TimeException;
use function Thesis\Amqp\Internal\address;
use function Thesis\Async\now;
use function Thesis\Async\synchronized;
use function Thesis\Async\timeout;
use function Thesis\Async\timeoutOr;
use function Thesis\Net\connect;
use function Thesis\Time\ns;
use function Thesis\Time\sec;

/**
 * A connection to RabbitMQ that reconnects. A passive object until {@see start()} (agents/services.md):
 *
 *     $client = new Client(Config::fromUri('amqp://guest:guest@localhost:5672/'));
 *
 *     async(static function (Group $group) use ($client) {
 *         $client->start($group);
 *
 *         try {
 *             $channel = $client->channel();
 *             // ...
 *         } finally {
 *             shield(static fn() => timeout(sec(5), $client->stop(...)));
 *         }
 *     });
 *
 * A lost connection takes its channels with it: they throw {@see ConnectionClosed}, and so do their consumers
 * and the publishes waiting for a confirm. The client connects again in the background, {@see channel()}
 * waits for it, and the application opens its channels and consumers anew. Nothing is recovered behind its back:
 * delivery tags start anew, and a declaration or a consumer would be repeated in an order it does not control.
 *
 * @api
 */
final class Client implements Service
{
    private const int INITIAL_BACKOFF_NS = 100 * 1_000_000;

    /**
     * Resolves after the initial handshake, even if stop() arrives during startup.
     *
     * @var ?Deferred<Task<void>|null>
     */
    private ?Deferred $supervisor = null;

    private bool $closing = false;

    private readonly Mutex $closeMutex;

    private ?Connection $connection = null;

    /**
     * The next connection that comes up, or why none will.
     *
     * @var Deferred<Connection>
     */
    private Deferred $next;

    /**
     * Completed by {@see stop()}: ends the wait between reconnects.
     *
     * @var Deferred<null>
     */
    private readonly Deferred $stopped;

    /**
     * Does no I/O.
     */
    public function __construct(
        public readonly Config $config,
    ) {
        $this->next = new Deferred();
        $this->stopped = new Deferred();
        $this->closeMutex = new Mutex();
    }

    /**
     * Connects to the first host of the config that accepts, performs the handshake in the calling fiber
     * and returns: the client is ready. The reader, the heartbeats and the reconnects run as daemons of $group,
     * so the client works until {@see stop()} or the end of the group.
     *
     * @throws ConnectionFailed if no host completes the connection and handshake
     * @throws \ValueError if a handshake field cannot be encoded
     * @throws TimeException if the connection deadline is out of range
     * @throws \LogicException if already starting, already started or the group has shut down
     * @throws TaskCancelled if the connection attempt or service group was cancelled during startup
     * @throws Cancelled if the calling task was cancelled during startup
     */
    public function start(Group $group): void
    {
        if ($this->supervisor !== null) {
            throw new \LogicException('The client has already started.');
        }

        /** @var Deferred<Task<void>|null> */
        $supervisor = new Deferred();
        $this->supervisor = $supervisor;

        try {
            $connection = $this->connect();

            if ($this->closing) {
                $connection->terminate(new ConnectionClosed('The client is closed.', ReplyCode::ReplySuccess));

                $supervisor->complete(null);

                return;
            }

            $task = $group->daemon(function () use ($connection) {
                try {
                    $this->supervise($connection);
                } finally {
                    if (!$this->next->isDone) {
                        $this->next->fail(new ConnectionClosed('The client is stopped.'));
                    }
                }
            });

            if ($task->isDone) {
                $task->await();
            }

            $this->up($connection);
            $supervisor->complete($task);
        } catch (\Throwable $exception) {
            if (isset($connection)) {
                $connection->terminate(new ConnectionClosed('The client failed to start.'));
            }

            $supervisor->complete(null);
            $this->supervisor = null;
            $waiting = $this->next;
            $this->next = new Deferred();

            if (!$waiting->isDone) {
                $waiting->fail($exception instanceof Cancelled
                    ? new ConnectionFailed('The first connection attempt was cancelled.', previous: $exception)
                    : $exception);
            }

            throw $exception;
        }
    }

    /**
     * Opens a channel. While the client reconnects, waits for the connection: bound it with `timeout()`.
     * If start() throws Cancelled, the waiter gets ConnectionFailed with that cancellation as its cause.
     * Other startup failures, including TaskCancelled, reach the waiter unchanged.
     *
     * @throws ConnectionClosed if the client is closed, or the connection is lost and reconnects are off
     * @throws \LogicException if start() has not been called or the service group shuts down during startup
     * @throws AmqpException if connecting or opening the channel fails
     * @throws \ValueError if a handshake field cannot be encoded during startup
     * @throws TimeException if the connection deadline is out of range during startup
     * @throws TaskCancelled if the connection attempt or service group was cancelled during startup
     * @throws Cancelled if cancellation interrupts the wait
     */
    public function channel(): Channel
    {
        while (true) {
            $connection = $this->awaitConnection();

            try {
                return $connection->openChannel();
            } catch (AmqpException $exception) {
                // Lost while opening the channel: the next connection will do. Any other failure is thrown,
                // retrying it on a live connection would spin.
                if ($connection->closed === null || $this->closing || !$this->config->reconnect) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * Closes gracefully: cancels the consumers (their iterations end), waits for the confirms of the publishes
     * in flight, closes the connection with the server. Bound it with `timeout()` and `shield()`.
     * Waits for the reader and reconnect loop to finish.
     *
     * @throws Cancelled if cancellation interrupts the wait
     * @throws TaskCancelled if the supervisor was cancelled
     * @throws \Throwable if the supervisor fails
     */
    public function stop(): void
    {
        $supervisor = $this->supervisor;

        if ($supervisor === null) {
            return;
        }

        if (!$this->closing) {
            $this->closing = true;
            $this->stopped->complete(null);
        }

        try {
            synchronized($this->closeMutex, fn() => $this->connection?->close());
        } finally {
            if (!$this->next->isDone) {
                $this->next->fail(new ConnectionClosed('The client is closed.', ReplyCode::ReplySuccess));
            }
        }

        $supervisor->await()?->await();
    }

    private function awaitConnection(): Connection
    {
        if ($this->supervisor === null) {
            throw new \LogicException('The client is not running: call start() first.');
        }

        if ($this->closing) {
            throw new ConnectionClosed('The client is closed.', ReplyCode::ReplySuccess);
        }

        $connection = $this->connection;

        if ($connection !== null && $connection->closed === null) {
            return $connection;
        }

        return $this->next->await();
    }

    private function up(Connection $connection): void
    {
        $this->connection = $connection;
        $next = $this->next;
        $this->next = new Deferred();
        $next->complete($connection);
    }

    private function supervise(Connection $connection): void
    {
        $backoff = self::INITIAL_BACKOFF_NS;

        while (true) {
            $openedAt = now();
            $connection->run();

            if ($this->closing) {
                return;
            }

            if (!$this->config->reconnect) {
                $this->next->fail($connection->closed ?? new ConnectionClosed('The connection is lost.'));

                return;
            }

            // Only a connection that has lived starts the backoff anew: a broker that accepts and drops at once
            // (a limit of connections, a node going down) must not be retried every 100 ms.
            if (now()->sub($openedAt) > sec(30)) {
                $backoff = self::INITIAL_BACKOFF_NS;
            }

            $connection = $this->reconnect($backoff);

            if ($connection === null) {
                return;
            }

            $this->up($connection);
        }
    }

    /**
     * @return ?Connection null if the client is closed meanwhile
     */
    private function reconnect(int &$backoff): ?Connection
    {
        while (true) {
            $delay = ns(random_int(intdiv($backoff, 2), $backoff));
            $backoff = min(30 * 1_000_000_000, $backoff * 2);
            timeoutOr($delay, $this->stopped->await(...));

            if ($this->closing) {
                return null;
            }

            try {
                $connection = $this->connect();
            } catch (ConnectionFailed) {
                continue;
            }

            // stop() has come during the handshake: it could not see this connection.
            if ($this->closing) { // @phpstan-ignore if.alwaysFalse (stop() runs while connect() waits)
                $connection->terminate(new ConnectionClosed('The client is closed.', ReplyCode::ReplySuccess));

                return null;
            }

            return $connection;
        }
    }

    /**
     * @throws ConnectionFailed
     */
    private function connect(): Connection
    {
        $defaultPort = $this->config->tls === null ? 5672 : 5671;
        $failures = [];
        $last = null;

        foreach ($this->config->hosts as $host) {
            [$name, $port] = address($host, $defaultPort);

            try {
                return timeout(
                    $this->config->connectTimeout,
                    fn() => Connection::open(connect($name, $port, $this->config->tls), $this->config),
                );
            } catch (IoException|AmqpException|TimedOut $exception) {
                $last = $exception;
                $failures[] = "{$host}: {$exception->getMessage()}";
            }
        }

        throw new ConnectionFailed(
            message: 'Failed to connect to RabbitMQ. ' . implode(' ', $failures),
            previous: $last,
        );
    }
}
