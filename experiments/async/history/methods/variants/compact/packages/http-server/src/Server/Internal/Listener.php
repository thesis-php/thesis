<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Psr\Clock\ClockInterface;
use Thesis\Async\Cancelled;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\Internal\Task;
use Thesis\Dispatcher;
use Thesis\Http\ContentCoding\Internal\Codings;
use Thesis\Http\ContentDecoder;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Config\TrustedProxy;
use Thesis\Http\Server\Context;
use Thesis\Http\Server\Event;
use Thesis\Http\Server\RequestIdGenerator;
use Thesis\Net\Address;
use Thesis\Net\Server;
use Thesis\Net\ServerTls;
use Thesis\Net\Socket;
use Thesis\Net\SocketClosed;
use Thesis\Net\TlsFailed;
use Thesis\Net\TlsInfo;
use Time\Duration;
use function Thesis\Async\async;
use function Thesis\Async\now;
use function Thesis\Async\timeout;
use function Thesis\Async\timeoutOr;
use function Thesis\Http\Internal\quote;
use const Thesis\Time\ZERO_DURATION;

/**
 * @internal
 * @phpstan-import-type ClosureHandler from \Thesis\Http\Server
 */
final class Listener
{
    public ?Address $address {
        get => $this->socketListener->isClosed ? null : $this->socketListener->address;
    }

    public private(set) bool $isReady = false;

    /**
     * @var \SplObjectStorage<Connection, Socket>
     */
    private readonly \SplObjectStorage $connections;

    /**
     * @var ?Deferred<null>
     */
    private ?Deferred $drained = null;

    private ?Duration $shutdownStarted = null;

    private int $forcedConnections = 0;

    /**
     * @var ?Deferred<null>
     */
    private ?Deferred $slotAvailable = null;

    private readonly ?Dispatcher $connectionAccepted;

    private readonly ?Dispatcher $connectionClosed;

    private readonly ?Dispatcher $requestStarted;

    private readonly ?Dispatcher $requestEnded;

    /**
     * @param ClosureHandler $handler
     * @param Codings<ContentDecoder> $decoders
     * @param positive-int $maxConnections
     */
    public function __construct(
        private readonly Server $socketListener,
        private readonly \Closure $handler,
        private readonly Config $config,
        private readonly Codings $decoders,
        private readonly ?ServerTls $tls,
        private readonly int $maxConnections,
        private readonly Context $context,
        private readonly ClockInterface $clock,
        private readonly RequestIdGenerator $requestIdGenerator,
        private readonly ?TrustedProxy $trustedProxy = null,
    ) {
        $this->connections = new \SplObjectStorage();
        $this->connectionAccepted = $context->dispatcher->for(Event\ConnectionAccepted::class);
        $this->connectionClosed = $context->dispatcher->for(Event\ConnectionClosed::class);
        $this->requestStarted = $context->dispatcher->for(Event\RequestStarted::class);
        $this->requestEnded = $context->dispatcher->for(Event\RequestEnded::class);
    }

    public function run(): void
    {
        try {
            async($this->serve(...), label: 'HTTP listener tasks');
        } finally {
            $this->socketListener->close();
            $this->context->dispatcher->dispatch(new Event\ServerStopped(
                address: $this->socketListener->address,
                forcedConnections: $this->forcedConnections,
            ));
        }
    }

    public function stop(?Duration $shutdownStarted = null): void
    {
        $this->shutdownStarted ??= $shutdownStarted ?? now();
        $this->socketListener->close();

        foreach ($this->connections as $connection) {
            $connection->stop();
        }
    }

    private function serve(Group $group): void
    {
        $idle = self::deadlines($group, $this->config->idleTimeout);
        $writes = ($this->config->writeTimeout <=> $this->config->idleTimeout) === 0
            ? $idle
            : self::deadlines($group, $this->config->writeTimeout);
        $group->daemon(fn() => $this->accept($group, $idle, $writes), label: 'HTTP accept');

        try {
            $this->isReady = true;
            $this->context->dispatcher->dispatch(new Event\ServerStarted(
                address: $this->socketListener->address,
                tls: $this->tls !== null,
            ));

            try {
                $this->socketListener->awaitClose();
            } finally {
                $this->stop();
                $this->context->dispatcher->dispatch(new Event\ServerStopping(
                    address: $this->socketListener->address,
                    connections: $this->connections->count(),
                    timeout: $this->config->shutdownTimeout,
                ));
            }

            if ($this->connections->count() > 0) {
                $this->drained = new Deferred();
                \assert($this->shutdownStarted !== null);
                $remaining = $this->config->shutdownTimeout->sub(now()->sub($this->shutdownStarted));

                // A zero timeout cancels the task before it can await the drain.
                // @infection-ignore GreaterThan
                if ($remaining > ZERO_DURATION) {
                    timeoutOr($remaining, $this->drained->await(...));
                }

                foreach ($this->connections as $connection) {
                    if (!$this->connections[$connection]->isClosed) {
                        ++$this->forcedConnections;
                    }
                }
            }
        } finally {
            $this->socketListener->close();

            foreach ($this->connections as $connection) {
                $connection->close();
            }
        }
    }

    private static function deadlines(Group $group, Duration $timeout): ?SocketDeadlines
    {
        return $timeout > ZERO_DURATION ? new SocketDeadlines($group, $timeout) : null;
    }

    private function accept(Group $group, ?SocketDeadlines $idle, ?SocketDeadlines $writes): void
    {
        // run() owns the listener until the group joins its last connection.
        $owner = \WeakReference::create($this);
        // Share the immutable inputs without touching the listener's table on a wake.
        $context = $this->context;
        $handler = $this->handler;
        $decoders = $this->decoders;
        $requestIdGenerator = $this->requestIdGenerator;
        $serve = static fn(Connection $connection, Socket $socket, bool $fromTrustedProxy) => $connection->run(
            context: $context,
            handler: $handler,
            scheme: $socket->tls === null ? 'http' : 'https',
            fromTrustedProxy: $fromTrustedProxy,
            decoders: $decoders,
            requestIdGenerator: $requestIdGenerator,
            canPark: true,
        );

        while (!$this->socketListener->isClosed) {
            if ($this->connections->count() >= $this->maxConnections) {
                $this->slotAvailable = new Deferred();

                // On cancellation this acceptor exits for good. Clearing the field only releases the abandoned wait.
                // @infection-ignore UnwrapFinally
                try {
                    $this->slotAvailable->await();
                } finally {
                    $this->slotAvailable = null;
                }
            }
            $socket = $this->socketListener->accept();

            if ($socket === null) {
                return;
            }

            $connection = new Connection(
                input: $socket,
                output: $socket,
                config: $this->config,
                idle: $idle,
                writes: $writes,
                requestStarted: $this->requestStarted,
                requestEnded: $this->requestEnded,
                dispatcher: $this->context->dispatcher,
                clock: $this->clock,
            );
            $this->connections[$connection] = $socket;
            // The listener's connection table keeps the connection alive through close.
            $ref = \WeakReference::create($connection);
            $connection->task = $group->daemon(
                body: static fn() => self::serveConnection($owner, $ref->get(), $serve),
                label: 'HTTP connection',
            );
        }
    }

    /**
     * @param \WeakReference<self> $owner
     * @param \Closure(Connection, Socket, bool): void $serve
     */
    private static function serveConnection(\WeakReference $owner, ?Connection $connection, \Closure $serve): void
    {
        \assert($connection !== null);
        $socket = $connection->socket;
        \assert($socket !== null);
        $parked = false;

        try {
            $fromTrustedProxy = false;

            if ($connection->waiting === null) {
                $listener = $owner->get();
                \assert($listener !== null);
                $listener->connectionAccepted?->dispatch(new Event\ConnectionAccepted(
                    localAddress: $socket->localAddress,
                    remoteAddress: $socket->remoteAddress,
                ));

                if ($socket->isClosed) {
                    return;
                }

                $tls = $listener->tls;

                if ($tls !== null && !$listener->negotiateTls($socket, $tls)) {
                    return;
                }

                $fromTrustedProxy = $listener->trustedProxy?->matches($socket->remoteAddress) ?? false;
                unset($listener);
            }
            $serve($connection, $socket, $fromTrustedProxy);
            $wait = $connection->waiting;

            if ($wait !== null) {
                $task = Task::current();
                \assert($task !== null);
                $task->park($wait);
                $parked = true;
            }
        } catch (Cancelled $cancelled) {
            // The task already records its cancellation. Either exit runs the same connection cleanup.
            // @infection-ignore Throw_
            throw $cancelled;
        } catch (\Throwable $error) {
            $listener = $owner->get();
            \assert($listener !== null);

            if (!($error instanceof SocketClosed && $listener->socketListener->isClosed)) {
                $listener->notifyConnectionEnd(new Event\ConnectionHandlingFailed(
                    localAddress: $socket->localAddress,
                    remoteAddress: $socket->remoteAddress,
                    error: $error,
                ));
            }
        } finally {
            if (!$parked) {
                $listener = $owner->get();
                \assert($listener !== null);
                $connection->close();
                unset($listener->connections[$connection]);

                if ($listener->slotAvailable !== null && !$listener->slotAvailable->isDone) {
                    $listener->slotAvailable->complete(null);
                }

                if ($listener->connections->count() === 0) {
                    $listener->drained?->complete(null);
                }

                if ($listener->connectionClosed !== null) {
                    $listener->notifyConnectionEnd(new Event\ConnectionClosed(
                        localAddress: $socket->localAddress,
                        remoteAddress: $socket->remoteAddress,
                    ));
                }
            }
        }
    }

    private function negotiateTls(Socket $socket, ServerTls $tls): bool
    {
        try {
            timeout($this->config->tlsHandshakeTimeout, static fn() => $socket->enableTls($tls));

            // A successful enableTls() has set the TLS information.
            /** @var TlsInfo */
            $info = $socket->tls;
            $protocol = $info->alpnProtocol;

            if ($protocol !== null && $protocol !== 'http/1.1') {
                throw new TlsFailed('The negotiated TLS application protocol is not HTTP/1.1.');
            }
        } catch (\Throwable $error) {
            if ($error instanceof Cancelled) {
                throw $error;
            }

            if ($error instanceof SocketClosed && $this->socketListener->isClosed) {
                // Closing the connection sets its remaining request count to zero, so run() would return immediately.
                // @infection-ignore FalseValue
                return false;
            }

            $this->notifyConnectionEnd(new Event\TlsHandshakeFailed(
                localAddress: $socket->localAddress,
                remoteAddress: $socket->remoteAddress,
                error: $error,
            ));

            return false;
        }

        return true;
    }

    private function notifyConnectionEnd(
        Event\ConnectionClosed|Event\ConnectionHandlingFailed|Event\TlsHandshakeFailed $event,
    ): void {
        try {
            $this->context->dispatcher->dispatch($event);
        } catch (\Throwable $error) {
            if ($error instanceof Cancelled) {
                throw $error;
            }

            $message = \sprintf(
                '%s subscriber failed: %s %s',
                $event::class,
                get_debug_type($error),
                quote($error->getMessage()),
            );

            if (!$event instanceof Event\ConnectionClosed) {
                $cause = $event->error;
                $message .= \sprintf('; original error: %s %s', get_debug_type($cause), quote($cause->getMessage()));
            }

            // If a PHP log handler observes cancellation, the task still ends cancelled after connection cleanup.
            // @infection-ignore CatchBlockRemoval
            try {
                error_log($message);
            } catch (Cancelled $cancelled) {
                throw $cancelled;
            } catch (\Throwable) {
                // A failing log destination exhausts the fallback for this connection.
            }
        }
    }
}
