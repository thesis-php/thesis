<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal\Cluster;

use Thesis\Async\Cancelled;
use Thesis\Async\Group;
use Thesis\Async\Once;
use Thesis\Async\OnceCancelled;
use Thesis\Async\Task;
use Thesis\Async\TaskCancelled;
use Thesis\Async\TimedOut;
use Thesis\Kafka\Config;
use Thesis\Kafka\Config\Endpoint;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Exception\ConnectionClosed;
use Thesis\Kafka\Exception\ConnectionFailed;
use Thesis\Kafka\Internal\Connection;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Internal\RequestLimit;
use Thesis\Kafka\Internal\TransactionProtocol;
use Thesis\Kafka\Protocol\Generated;
use function Thesis\Async\timeout;

/**
 * The connections to one broker, one per {@see Connection\Kind}: a long Fetch or a slow admin request
 * does not hold the answers to other requests back.
 *
 * @internal
 */
final class Broker
{
    public bool $isAlive {
        get => $this->alive !== [];
    }

    /**
     * @var array<value-of<Connection\Kind>, Connection>
     */
    private array $alive = [];

    /**
     * The connects in progress. The first caller connects, the others wait for it.
     *
     * @var array<value-of<Connection\Kind>, Once<Connection>>
     */
    private array $opening = [];

    /**
     * @var array<value-of<Connection\Kind>, Task<Connection>>
     */
    private array $connecting = [];

    private bool $isClosed = false;

    /**
     * @param Group $group the group of the client, it runs the readers of the connections
     */
    public function __construct(
        public readonly NodeId $nodeId,
        public readonly Endpoint $endpoint,
        private readonly Group $group,
        private readonly Config $config,
        private readonly ContextLogger $logger,
        private readonly TransactionProtocol $transactions = new TransactionProtocol(),
    ) {}

    /**
     * @template T of Generated\Response
     * @param Generated\Request<T> $request
     * @return ($reply is Connection\Reply::Expected ? T : null)
     * @throws Exception
     */
    public function request(
        Generated\Request $request,
        Connection\Reply $reply = Connection\Reply::Expected,
        ?RequestLimit $limit = null,
    ): mixed {
        return $this->connection(Connection\Kind::for($request))->call(new Connection\Call($request), $reply, $limit);
    }

    public function closeConnection(Connection\Kind $kind): void
    {
        ($this->alive[$kind->value] ?? null)?->close();
    }

    public function close(): void
    {
        $this->isClosed = true;

        foreach ($this->connecting as $task) {
            $task->cancel();
        }

        $connections = $this->alive;
        $this->alive = [];

        foreach ($connections as $connection) {
            $connection->close();
        }
    }

    /**
     * @throws Exception
     */
    private function connection(Connection\Kind $kind): Connection
    {
        $connection = $this->alive[$kind->value] ?? null;

        if ($connection !== null) {
            return $connection;
        }

        // The first caller connects in its own task. When it is cancelled, another waiting caller connects.
        $opening = $this->opening[$kind->value] ??= new Once(fn() => $this->open($kind), retryOnCancel: true);

        try {
            return $opening->await();
        } catch (OnceCancelled $cancelled) {
            throw new ConnectionFailed($this->endpoint, $cancelled);
        }
    }

    /**
     * @throws Exception
     */
    private function open(Connection\Kind $kind): Connection
    {
        $opened = null;

        try {
            // The time limit covers the TCP connection, TLS, ApiVersions and SASL.
            $connection = timeout(
                $this->config->connectTimeout->add($this->config->requestTimeout),
                function (Group $group) use ($kind, &$opened) {
                    if ($this->isClosed) {
                        throw new ConnectionClosed("Broker is closed: {$this->endpoint}.");
                    }

                    // close() can interrupt the handshake without cancelling the caller of the shared Once.
                    $task = $group->task(function () use (&$opened) {
                        $opened = Connection::open($this->group, $this->config, $this->endpoint, $this->logger, $this->transactions);

                        return $opened;
                    });
                    $this->connecting[$kind->value] = $task;

                    try {
                        return $task->await();
                    } finally {
                        unset($this->connecting[$kind->value]);
                    }
                },
            );
        } catch (Cancelled $cancelled) {
            // Cancellation can win after the handshake finished but before await() returned.
            $opened?->close();

            throw $cancelled;
        } catch (\Throwable $exception) {
            $opened?->close();
            // A failed Once keeps its failure, so the next request needs a new one.
            unset($this->opening[$kind->value]);

            if ($exception instanceof TaskCancelled && $this->isClosed) {
                throw new ConnectionClosed("Broker is closed: {$this->endpoint}.");
            }

            throw $exception instanceof TimedOut ? new ConnectionFailed($this->endpoint, $exception) : $exception;
        }

        unset($this->opening[$kind->value]);

        if ($this->isClosed) {
            $connection->close();

            throw new ConnectionClosed("Broker is closed: {$this->endpoint}.");
        }

        // A reader can close the connection before open() returns. Register before publishing it.
        $connection->onClose(function () use ($kind, $connection) {
            if (($this->alive[$kind->value] ?? null) === $connection) {
                unset($this->alive[$kind->value]);
            }
        });
        $this->alive[$kind->value] = $connection;

        return $connection;
    }
}
