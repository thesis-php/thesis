<?php

declare(strict_types=1);

namespace Thesis\Http;

use Psr\Clock\ClockInterface;
use Thesis\Async\Cancelled;
use Thesis\Async\Group;
use Thesis\Async\Service;
use Thesis\Async\Task;
use Thesis\Async\TaskCancelled;
use Thesis\Dispatcher;
use Thesis\Http\ContentCoding\Deflate;
use Thesis\Http\ContentCoding\Gzip;
use Thesis\Http\ContentCoding\Internal\Codings;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Config\TcpEndpoint;
use Thesis\Http\Server\Config\UnixEndpoint;
use Thesis\Http\Server\Context;
use Thesis\Http\Server\ErrorHandler;
use Thesis\Http\Server\ErrorHandler\HtmlErrorHandler;
use Thesis\Http\Server\Internal\Listener;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\RequestIdGenerator;
use Thesis\Http\Server\Response;
use Thesis\Net\Address;
use Thesis\Net\ListenFailed;
use Thesis\Net\Server as SocketListener;
use Thesis\Time\WallClock;
use function Thesis\Async\async;
use function Thesis\Async\checkpoint;
use function Thesis\Async\now;
use function Thesis\Async\shield;

/**
 * An HTTP/1 server serving one or more TCP or Unix endpoints.
 *
 * @api
 * @phpstan-type Handler callable(Request, Context): Response
 * @phpstan-type ClosureHandler \Closure(Request, Context): Response
 */
final class Server implements Service
{
    /**
     * @var ?Task<void>
     */
    private ?Task $task = null;

    /**
     * @var list<Listener>
     */
    private array $listeners = [];

    /**
     * @var list<Address> bound addresses in configuration order
     */
    public array $addresses {
        get {
            $addresses = [];

            foreach ($this->listeners as $listener) {
                if (($address = $listener->address) !== null) {
                    $addresses[] = $address;
                }
            }

            return $addresses;
        }
    }

    /**
     * The bound address while listening, including the port assigned by the OS.
     */
    public ?Address $address {
        get => ($this->listeners[0] ?? null)?->address;
    }

    /**
     * @var ClosureHandler
     */
    private readonly \Closure $handler;

    /**
     * @var Codings<ContentDecoder>
     */
    private readonly Codings $decoders;

    private readonly Context $context;

    /**
     * @param Handler $handler
     * @param ?iterable<ContentDecoder> $decoders null enables all supported built-in decoders, an empty list disables them
     * @throws \ValueError if a decoder name is invalid or already registered
     */
    public function __construct(
        public readonly Config $config,
        callable $handler,
        Dispatcher $dispatcher = new Dispatcher(),
        ErrorHandler $errorHandler = new HtmlErrorHandler(),
        private readonly ClockInterface $clock = new WallClock(),
        ?iterable $decoders = null,
        private readonly RequestIdGenerator $requestIdGenerator = new RequestIdGenerator\FromHeader(),
    ) {
        if ($decoders === null) {
            $decoders = [];

            if (Gzip::isSupported()) {
                $decoders[] = new Gzip();
            }

            if (Deflate::isSupported()) {
                $decoders[] = new Deflate();
            }
        }

        $this->decoders = new Codings($decoders);
        $this->context = new Context($errorHandler, $dispatcher);
        $this->handler = $handler(...);
    }

    /**
     * Starts serving in the supplied group and returns once its daemon owns shutdown.
     * Call stop() to let active exchanges finish within the configured deadline.
     * A failed start releases all bound listeners before rethrowing the failure.
     *
     * @throws ListenFailed if the endpoint cannot be bound
     * @throws \LogicException if already starting, already started or the group has shut down
     * @throws TaskCancelled if the server task or its group was cancelled during startup
     * @throws Cancelled if the calling task was cancelled during startup
     * @throws \Throwable if the serving task fails before all listeners are ready
     */
    public function start(Group $group): void
    {
        if ($this->listeners !== []) {
            throw new \LogicException('The server has already started.');
        }

        try {
            foreach ($this->config->endpoints as $endpoint) {
                $this->listeners[] = $this->bind($endpoint);
            }

            $this->task = $group->daemon($this->run(...), label: 'HTTP server');

            foreach ($this->listeners as $listener) {
                while (!$listener->isReady && !$this->task->isDone) {
                    checkpoint();
                }

                if (!$listener->isReady) {
                    $this->task->await();
                }
            }
        } catch (\Throwable $error) {
            $this->closeListeners();

            if ($this->task !== null) {
                $this->task->cancel();

                try {
                    shield($this->task->await(...));
                } catch (\Throwable) {
                    // Report the original startup failure after the daemon has released its listeners.
                }
            }
            $this->listeners = [];
            $this->task = null;

            throw $error;
        }
    }

    /**
     * Stops accepting connections and waits for the server and its active exchanges to finish.
     * Returns immediately before startup.
     * Call from outside all server-owned tasks, including request handlers and server event subscribers.
     *
     * @throws Cancelled if cancellation interrupts the wait
     * @throws TaskCancelled if the serving task was cancelled
     * @throws \Throwable if the serving task fails
     */
    public function stop(): void
    {
        $this->closeListeners();
        $this->task?->await();
    }

    private function closeListeners(): void
    {
        $started = now();

        foreach ($this->listeners as $listener) {
            $listener->stop($started);
        }
    }

    private function run(): void
    {
        async(function (Group $group) {
            foreach ($this->listeners as $listener) {
                $group->task($listener->run(...), label: 'HTTP listener');
            }
        }, label: 'HTTP listeners');
    }

    private function bind(TcpEndpoint|UnixEndpoint $endpoint): Listener
    {
        $socketListener = match (true) {
            $endpoint instanceof TcpEndpoint => SocketListener::listen(
                host: $endpoint->address->ip,
                port: $endpoint->address->port,
                backlog: $endpoint->backlog,
                reusePort: $endpoint->reusePort,
                noDelay: $endpoint->noDelay,
            ),
            $endpoint instanceof UnixEndpoint => SocketListener::listenUnix($endpoint->path, $endpoint->backlog),
        };

        return new Listener(
            socketListener: $socketListener,
            handler: $this->handler,
            config: $this->config,
            decoders: $this->decoders,
            tls: $endpoint->tls ?? $this->config->tls,
            maxConnections: $endpoint->maxConnections ?? $this->config->maxConnections,
            context: $this->context,
            clock: $this->clock,
            requestIdGenerator: $this->requestIdGenerator,
            trustedProxy: $endpoint instanceof TcpEndpoint ? $endpoint->trustedProxy : null,
        );
    }
}
