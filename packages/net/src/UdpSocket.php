<?php

declare(strict_types=1);

namespace Thesis\Net;

use Thesis\Async\Cancelled;
use Thesis\Async\StreamWatcher;
use Thesis\Io\Closer;
use Thesis\Io\ConcurrentRead;
use Thesis\Io\ReadFailed;
use Thesis\Io\WriteFailed;
use function Thesis\Net\Internal\inetAddress;
use function Thesis\Net\Internal\lastError;

/**
 * A bound UDP socket created by {@see UdpSocket::bind()}.
 *
 * @api
 */
final class UdpSocket implements Closer
{
    // This buffer fits both the IPv4 payload limit (65,507 bytes) and the IPv6 limit (65,527).
    // @infection-ignore DecrementInteger, IncrementInteger
    private const int RECEIVE_BUFFER = 65_535;

    /**
     * Binds a UDP socket to a local IP address.
     *
     * @param non-empty-string $host IPv4 or IPv6, optionally bracketed for IPv6
     * @param int<0, 65535> $port pass 0 to let the OS choose a port
     * @throws ListenFailed if the address cannot be bound
     * @throws \ValueError if $host is not an IP address
     */
    public static function bind(string $host, int $port): self
    {
        $address = new InetAddress(ip: Internal\ip($host) ?? $host, port: $port);

        return new self(Internal\listen('udp://' . $address, [], STREAM_SERVER_BIND));
    }

    public readonly InetAddress $localAddress;

    public bool $isClosed {
        get => $this->stream === null;
    }

    /**
     * @var ?resource
     */
    private mixed $stream;

    private readonly StreamWatcher $watcher;

    private bool $isReceiving = false;

    /**
     * @param resource $stream a bound UDP socket
     */
    private function __construct(mixed $stream)
    {
        stream_set_blocking($stream, false);
        $name = stream_socket_get_name($stream, false);
        \assert($name !== false);
        $this->localAddress = inetAddress($name);
        $this->stream = $stream;
        // recvfrom reads whole datagrams. Level reads would only add PHP's buffer scan to polling.
        // @infection-ignore TrueValue
        $this->watcher = new StreamWatcher($stream, unbuffered: true);
    }

    /**
     * Receives one complete datagram, including an empty one. A cancelled receive consumes no datagram.
     * @throws ConcurrentRead if another receive is in progress
     * @throws ReadFailed if the socket fails to receive the datagram
     * @throws SocketClosed if the socket closes before or during the wait
     * @throws Cancelled if cancellation interrupts the wait
     */
    public function receive(): Datagram
    {
        if ($this->isClosed) {
            throw new SocketClosed('The socket is closed.');
        }

        if ($this->isReceiving) {
            throw new ConcurrentRead('A receive is already in progress.');
        }

        $this->isReceiving = true;

        try {
            $this->watcher->awaitReadable();
            $stream = $this->stream ?? throw new SocketClosed('The socket is closed.');
            error_clear_last();
            $bytes = @stream_socket_recvfrom($stream, length: self::RECEIVE_BUFFER, address: $peer);

            if ($bytes === false) {
                throw new ReadFailed(lastError('Failed to receive a datagram.'));
            }

            \assert(\is_string($peer));

            // recvfrom keeps its full buffer allocated even when the payload is short.
            return new Datagram(pack('a*', $bytes), inetAddress($peer));
        } finally {
            $this->isReceiving = false;
        }
    }

    /**
     * Sends the bytes as a single datagram. A cancelled send leaves the socket open and sends nothing.
     * @throws WriteFailed if the socket cannot send the datagram
     * @throws SocketClosed if the socket closes before or during the wait
     * @throws Cancelled if cancellation interrupts the wait
     */
    public function send(InetAddress $destination, string $bytes): void
    {
        $this->watcher->awaitWritable();
        $stream = $this->stream ?? throw new SocketClosed('The socket is closed.');
        // sendto reports the OS error in its own warning on failure.
        // @infection-ignore FunctionCallRemoval
        error_clear_last();

        if (@stream_socket_sendto($stream, $bytes, flags: 0, address: (string) $destination) !== \strlen($bytes)) {
            throw new WriteFailed(lastError('Failed to send a datagram.'));
        }
    }

    public function close(): void
    {
        if ($this->stream !== null) {
            $this->watcher->close();
            @fclose($this->stream);
            $this->stream = null;
        }
    }

    private function __clone() {}
}
