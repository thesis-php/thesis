<?php

declare(strict_types=1);

namespace Thesis\Net;

use Thesis\Async\Cancelled;
use Thesis\Async\Deferred;
use Thesis\Async\Pacer;
use Thesis\Async\StreamWatcher;
use function Thesis\Async\onTimer;
use function Thesis\Net\Internal\address;
use function Thesis\Time\ns;

/**
 * {@see SocketListener::listen()} and {@see SocketListener::listenUnix()} create a listening socket.
 *
 * @api
 */
final class SocketListener
{
    /**
     * Accepts that find a connection at once before one yields, so that a flood of connections
     * does not starve the ones already accepted.
     */
    private const int ACCEPTS_PER_TICK = 16;

    /**
     * Listens on a TCP port. Accepted sockets have Nagle's algorithm turned off unless $noDelay is false.
     *
     * @param non-empty-string $host Pass '0.0.0.0' for all IPv4 interfaces, '::' or '[::]' for all interfaces
     *     (including IPv4 unless the OS disables it), or '127.0.0.1' for local clients only.
     *     The method accepts an IP address so binding does not depend on DNS.
     * @param int<0, 65535> $port Pass 0 to let the OS pick a free port. See {@see SocketListener::$address}.
     * @param positive-int $backlog connections the OS keeps until they are accepted, capped by the OS (somaxconn)
     * @param bool $reusePort lets the OS distribute connections among listeners on the same port (SO_REUSEPORT)
     * @throws ListenFailed if the address cannot be bound
     * @throws \ValueError if $host is not an IP address
     */
    public static function listen(
        string $host,
        int $port,
        int $backlog = 511,
        bool $reusePort = false,
        bool $noDelay = true,
    ): self {
        $address = new InetAddress(ip: Internal\ip($host) ?? $host, port: $port);

        return self::create(Internal\listen(
            uri: 'tcp://' . $address,
            options: [
                'backlog' => $backlog,
                'so_reuseport' => $reusePort,
                'tcp_nodelay' => $noDelay,
            ],
        ));
    }

    /**
     * Listens on a Unix socket. The file must not exist: remove a stale one first.
     * {@see SocketListener::close()} checks the file identity before cleanup. Coordinate changes to the path with other
     * processes during bind and close.
     *
     * @param non-empty-string $path
     * @param positive-int $backlog
     * @throws ListenFailed if the address cannot be bound
     */
    public static function listenUnix(string $path, int $backlog = 511): self
    {
        return self::create(
            stream: Internal\listen('unix://' . $path, ['backlog' => $backlog]),
            unixPath: $path,
        );
    }

    /**
     * @param resource $stream a listening socket, owned from now on
     * @param ?non-empty-string $unixPath the path of a Unix socket, removed by {@see close()}
     */
    private static function create(mixed $stream, ?string $unixPath = null): self
    {
        // A blocking listener would hang in accept() if another process took the connection between the poll
        // of stream_socket_accept() and its accept: no test can time that.
        // @infection-ignore FalseValue, FunctionCallRemoval
        stream_set_blocking($stream, false);

        return new self(
            stream: $stream,
            // Accept has no PHP read buffer. Level reads would only add a buffer scan to polling.
            watcher: new StreamWatcher($stream, unbuffered: /* @infection-ignore TrueValue */ true),
            address: $unixPath === null
                ? address(stream_socket_get_name($stream, false), unix: false)
                : new UnixAddress(path: $unixPath),
            unixFile: $unixPath === null ? null : Internal\UnixSocketFile::capture($unixPath),
        );
    }

    public bool $isClosed {
        get => $this->stream === null;
    }

    /**
     * @var ?resource
     */
    private mixed $stream;

    private readonly Pacer $pacer;

    /**
     * @var ?Deferred<null>
     */
    private ?Deferred $closed = null;

    /**
     * @var array<int, \Closure(): void>
     */
    private array $retries = [];

    /**
     * @param resource $stream
     * @param Address $address bound address, with the port the OS chose if the requested port was 0
     */
    private function __construct(
        mixed $stream,
        private readonly StreamWatcher $watcher,
        public readonly Address $address,
        private readonly ?Internal\UnixSocketFile $unixFile,
    ) {
        $this->stream = $stream;
        $this->pacer = new Pacer(self::ACCEPTS_PER_TICK);
    }

    /**
     * Waits for the next connection. Closing the listener makes pending and future calls return null
     * so the accept loop ends by itself.
     *
     *     while (null !== $socket = $listener->accept()) {
     *         $group->task(static fn() => handle($socket));
     *     }
     *
     * No TLS handshake happens here, so that a slow client does not hold up the others:
     * call {@see Socket::enableTls()} in the task of the connection.
     *
     * @throws Cancelled if cancellation interrupts the wait
     */
    public function accept(): ?Socket
    {
        $this->pacer->pace();
        $backoff = 5 * 1_000_000;
        $woken = false;

        while ($this->stream !== null) {
            $client = @stream_socket_accept($this->stream, 0);

            if ($client !== false) {
                return $this->address instanceof UnixAddress
                    ? Socket::fromUnixStream($client)
                    : Socket::fromTcpStream($client);
            }

            if ($woken) {
                // Readable, but nothing to accept: another fiber has taken it, or accept() itself fails.
                // The process may be out of file descriptors, and retrying at once would spin.
                $woken = false;
                $this->backOff($backoff);
                $backoff = min(1_000_000_000, $backoff * 2);
            } else {
                // false only after close(), which ends the loop
                $woken = $this->watcher->awaitReadable();
            }
        }

        return null;
    }

    private function backOff(int $backoff): void
    {
        /** @var Deferred<null> */
        $retry = new Deferred();
        $wake = static function () use ($retry) {
            // The timer and close() can both run before accept() resumes.
            if (!$retry->isDone) {
                $retry->complete(null);
            }
        };
        $cancel = onTimer(ns($backoff), $wake);
        $id = spl_object_id($retry);
        $this->retries[$id] = $wake;

        try {
            $retry->await();
        } finally {
            unset($this->retries[$id]);
            $cancel();
        }
    }

    /**
     * Waits for {@see close()} without accepting a connection. Returns immediately if already closed.
     *
     * @throws Cancelled if cancellation interrupts the wait
     */
    public function awaitClose(): void
    {
        if (!$this->isClosed) {
            ($this->closed ??= new Deferred())->await();
        }
    }

    /**
     * Stops listening: waiting {@see accept()} calls return null, accepted sockets stay open.
     * For Unix sockets, checks the file identity before removing it. Processes sharing a path must
     * coordinate binding, replacement and cleanup. Idempotent.
     */
    public function close(): void
    {
        $stream = $this->stream;

        if ($stream === null) {
            return;
        }

        $this->stream = null;

        foreach ($this->retries as $wake) {
            $wake();
        }

        $this->watcher->close();
        $this->unixFile?->remove();
        @fclose($stream);

        $this->closed?->complete(null);
        $this->closed = null;
    }
}
