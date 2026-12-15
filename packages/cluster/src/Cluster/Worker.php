<?php

declare(strict_types=1);

namespace Thesis\Cluster;

use Thesis\Async\Group;
use Thesis\Cluster\Internal\CloseReports;
use Thesis\Cluster\Internal\Receiver;
use Thesis\Io\Buffer;
use Thesis\Io\IoException;
use Thesis\Io\Stream;
use Thesis\Net\Acceptor;
use Thesis\Net\InetAddress;
use Thesis\Net\ListenFailed;
use Thesis\Net\SocketChannel;
use function Thesis\Async\async;
use function Thesis\exceptionally;
use function Thesis\Net\listen;

/**
 * The worker's end of a cluster. Open it once in each child process.
 *
 * @api
 */
final class Worker
{
    /**
     * Reads this worker's configuration from its parent.
     *
     * @throws ClusterException if the control channel or configuration is unavailable
     */
    public static function connect(): self
    {
        return self::fromDescriptors(static fn(int $fd) => exceptionally(static fn() => fopen("php://fd/{$fd}", 'r+')));
    }

    /**
     * @internal
     * @param \Closure(int): resource $open
     */
    public static function fromDescriptors(\Closure $open): self
    {
        try {
            $control = new Stream($open(3), unbuffered: true);
            $buffer = new Buffer();
            $buffer->fillUntil($control, "\n");
            $line = $buffer->readUntil("\n");
            \assert($line !== null);
            $fields = explode(' ', $line);

            if (\count($fields) !== 5) {
                throw new ClusterException('Invalid worker configuration.');
            }

            [$position, $mode, $addresses, $limit, $noDelay] = $fields;
            $index = (int) $position;
            $backlog = (int) $limit;

            if ($index < 0
                || (string) $index !== $position
                || $backlog <= 0
                || (string) $backlog !== $limit
                || ($noDelay !== '0' && $noDelay !== '1')
            ) {
                throw new ClusterException('Invalid worker configuration.');
            }

            return new self(
                index: $index,
                distribution: Distribution::from($mode),
                addresses: array_map(InetAddress::fromString(...), explode(',', $addresses)),
                backlog: $backlog,
                noDelay: $noDelay === '1',
                control: $control,
                open: $open,
            );
        } catch (\ErrorException|IoException|\ValueError|\OverflowException $error) {
            throw new ClusterException('Cannot read the worker configuration.', previous: $error);
        }
    }

    /**
     * @var array<int, Acceptor>
     */
    private array $listeners = [];

    private bool $ready = false;

    private readonly ?CloseReports $reports;

    /**
     * @param non-negative-int $index position in the cluster, starting at zero
     * @param non-empty-list<InetAddress> $addresses
     * @param positive-int $backlog
     * @param \Closure(int): resource $open
     */
    private function __construct(
        public readonly int $index,
        public readonly Distribution $distribution,
        private readonly array $addresses,
        private readonly int $backlog,
        private readonly bool $noDelay,
        private readonly Stream $control,
        private readonly \Closure $open,
    ) {
        $this->reports = $distribution === Distribution::LeastConnections ? new CloseReports() : null;
    }

    /**
     * Opens one TCP listener or the channel receiving its sockets from the parent.
     * The application owns the returned acceptor and closes it during shutdown.
     *
     * @param int $index position in the parent's bind list, starting at zero
     * @throws \ValueError if the parent did not configure this listener
     * @throws \LogicException if the listener is already open
     * @throws ListenFailed if the worker cannot bind its port
     * @throws ClusterException if the worker cannot open its socket channel
     */
    public function listen(int $index = 0): Acceptor
    {
        $address = $this->addresses[$index] ?? throw new \ValueError("Unknown listener {$index}.");

        if (isset($this->listeners[$index])) {
            throw new \LogicException("This worker has already opened listener {$index}.");
        }

        try {
            return $this->listeners[$index] = match ($this->distribution) {
                Distribution::RoundRobin, Distribution::LeastConnections => new Receiver(
                    address: $address,
                    channel: new SocketChannel(
                        stream: ($this->open)(4 + $index),
                        onClose: $this->reports?->onClose(),
                    ),
                ),
                Distribution::ReusePort => listen(
                    host: $address->ip,
                    port: $address->port,
                    backlog: $this->backlog,
                    reusePort: true,
                    noDelay: $this->noDelay,
                ),
            };
        } catch (\ErrorException $error) {
            throw new ClusterException('Cannot open the socket channel.', previous: $error);
        }
    }

    /**
     * Tell the parent that the application has started and can serve connections.
     *
     * @throws \LogicException unless all listeners are open and this is the first readiness notification
     * @throws IoException if the control channel fails
     */
    public function ready(): void
    {
        if ($this->ready) {
            throw new \LogicException('Report readiness only once.');
        }

        $reply = 'R';

        // The application may open the listeners in a different order.
        foreach ($this->addresses as $index => $_) {
            $listener = $this->listeners[$index] ?? null;

            if ($listener === null || $listener->isClosed) {
                throw new \LogicException("Open listener {$index} before reporting readiness.");
            }

            $address = $listener->address;
            \assert($address instanceof InetAddress);
            $reply .= pack('n', $address->port);
        }

        $this->ready = true;
        $this->control->write($reply);
    }

    /**
     * Waits for the parent to request shutdown or exit. Stop the application afterwards.
     * With least connections, call this immediately after ready() to send close reports while waiting.
     *
     * @throws \LogicException if called before ready()
     * @throws IoException if the control channel fails
     */
    public function awaitStop(): void
    {
        if (!$this->ready) {
            throw new \LogicException('Report readiness before waiting for shutdown.');
        }

        $reports = $this->reports;
        $control = $this->control;

        if ($reports === null) {
            $control->read(1);

            return;
        }

        async(static function (Group $group) use ($reports, $control) {
            $group->daemon(static fn() => $reports->send($control), label: 'Connection reports');
            $control->read(1);
        });
    }

    private function __clone() {}
}
