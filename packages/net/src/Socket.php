<?php

declare(strict_types=1);

namespace Thesis\Net;

use Thesis\Async\Cancelled;
use Thesis\Async\Lock;
use Thesis\Async\Mutex;
use Thesis\Async\Pacer;
use Thesis\Async\StreamWatcher;
use Thesis\Async\TaskCancelled;
use Thesis\Io\Closer;
use Thesis\Io\ConcurrentRead;
use Thesis\Io\Reader;
use Thesis\Io\ReadFailed;
use Thesis\Io\UnexpectedEof;
use Thesis\Io\WriteFailed;
use Thesis\Io\Writer;
use Time\TimeException;
use function Thesis\Net\Internal\address;
use function Thesis\Net\Internal\lastError;

/**
 * A connected stream socket: TCP or Unix, plain or TLS. Every wait is a wait of thesis/async:
 * cancelled with the current scope and bounded by `timeout()`, so no method takes a timeout.
 *
 * Several fibers may write while a read is pending. Writes never interleave.
 *
 * @api
 */
final class Socket extends Reader\Exclusive implements Writer, Closer
{
    /**
     * Bytes passed to one fwrite() after a partial write, so that a large write is not copied for every syscall.
     */
    private const int WRITE_CHUNK = 1024 * 1024;

    /**
     * Maximum plaintext offered by one partial TLS write.
     */
    private const int TLS_WRITE_CHUNK = 16 * 1024;

    /**
     * fread() allocates its whole length up front, so one read is bounded whatever the caller asks for:
     * a length from a header must not cost its size in memory before a byte has arrived.
     */
    private const int MAX_READ = 1024 * 1024;

    /**
     * Reads and writes that do not wait before one yields: enough to drain a burst without a wait for each,
     * few enough that a peer sending without a pause, or reading faster than we write, cannot hold the event loop.
     */
    private const int OPS_PER_TICK = 16;

    /**
     * Connects over TCP. A host name is resolved by $resolver without blocking the event loop.
     * If it has several addresses, they are tried as RFC 8305 (Happy Eyeballs) recommends: alternating IPv6 and IPv4,
     * the next attempt starts once the previous one fails or after 250 ms, and the first to connect wins.
     *
     * There is no connect timeout: bound the call with `timeout()`, the TLS handshake included.
     * Without one, the OS gives up on an unreachable host in a minute or two.
     *
     * @param non-empty-string $host a host name or an IP address, IPv6 with or without brackets (a URL has them)
     * @param int<0, 65535> $port
     * @param ?ClientTls $tls if set, the handshake is done before returning; $host is the default peer name,
     *     an internationalized one in its ASCII form
     * @param bool $noDelay turns Nagle's algorithm off: a protocol batches its writes in a Buffer anyway,
     *     and Nagle would hold back the last small packet of every request
     * @param ?HostResolver $resolver {@see HostResolver\Dns::system()} if null
     * @throws ConnectFailed if the connection cannot be established
     * @throws TlsFailed if the handshake fails
     * @throws TimeException if a DNS deadline exceeds the range of the loop clock
     * @throws TaskCancelled if the group cancels the lookup or connection task
     * @throws Cancelled if cancellation of the scope interrupts the connection attempt
     */
    public static function connect(
        string $host,
        int $port,
        ?ClientTls $tls = null,
        bool $noDelay = true,
        ?HostResolver $resolver = null,
    ): self {
        $ip = Internal\ip($host);

        try {
            if ($ip !== null) {
                $source = [$ip];
                $peerName = $ip;
            } else {
                $resolver ??= HostResolver\Dns::system();
                $source = $resolver instanceof HostResolver\Dns
                    ? static fn(callable $onAddresses) => $resolver->resolve($host, $onAddresses)
                    : $resolver->resolve($host);
                $peerName = Internal\asciiHost($host) ?? $host;
            }

            $socket = Internal\Connector::tcp($source, $port, $noDelay, $peerName);
        } catch (DnsFailed $exception) {
            throw new ConnectFailed(
                message: "Failed to connect to {$host}:{$port}: {$exception->getMessage()}",
                previous: $exception,
            );
        }

        if ($tls !== null) {
            $socket->enableTls($tls);
        }

        return $socket;
    }

    /**
     * Connects to a Unix socket.
     *
     * @param non-empty-string $path
     * @throws ConnectFailed if the connection cannot be established
     * @throws Cancelled if cancellation interrupts the wait
     */
    public static function connectUnix(string $path): self
    {
        return Internal\Connector::unix($path);
    }

    /**
     * Two connected Unix sockets: what is written to one is read from the other.
     * For tests of a protocol, and for talking to a child process.
     *
     * @return array{self, self}
     * @throws \RuntimeException if the socket pair cannot be created
     */
    public static function pair(): array
    {
        error_clear_last();
        /** @var false|array{resource, resource} */
        $pair = @stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);

        if ($pair === false) {
            throw new \RuntimeException(lastError('Failed to create a socket pair.'));
        }

        [$left, $right] = $pair;

        return [self::fromUnixStream($left), self::fromUnixStream($right)];
    }

    /**
     * Takes ownership of a connected plaintext TCP stream and makes it non-blocking.
     *
     * @param resource $stream a stream with no buffered input and its own context for client TLS
     * @param ?non-empty-string $host the default TLS peer name (ASCII host name or unbracketed IP address)
     */
    public static function fromTcpStream(mixed $stream, ?string $host = null): self
    {
        return self::create($stream, unix: false, host: $host);
    }

    /**
     * Takes ownership of a connected plaintext Unix stream and makes it non-blocking.
     *
     * @param resource $stream a stream with no buffered input and its own context for client TLS
     * @param ?non-empty-string $peerPath absolute path for {@see connectPeer()} if the peer address is relative or unnamed
     */
    public static function fromUnixStream(mixed $stream, ?string $peerPath = null): self
    {
        return self::create($stream, unix: true, unixPeerPath: $peerPath);
    }

    /**
     * @param resource $stream
     * @param ?non-empty-string $host
     * @param ?non-empty-string $unixPeerPath
     */
    private static function create(mixed $stream, bool $unix, ?string $host = null, ?string $unixPeerPath = null): self
    {
        stream_set_blocking($stream, false);
        // A read goes straight to the socket: no bytes are left in a PHP buffer where the event loop does not see them,
        // and none are read ahead of enableTls().
        stream_set_read_buffer($stream, 0);

        return new self(
            stream: $stream,
            // The read buffer is disabled. Level reads would only add a buffer scan to polling.
            watcher: new StreamWatcher($stream, unbuffered: /* @infection-ignore TrueValue */ true),
            localAddress: address(stream_socket_get_name($stream, false), $unix),
            remoteAddress: address(stream_socket_get_name($stream, true), $unix),
            host: $host,
            unixPeerPath: $unixPeerPath,
        );
    }

    public bool $isClosed {
        get => $this->stream === null;
    }

    /**
     * What the handshake agreed on, null until {@see enableTls()} succeeds.
     */
    public private(set) ?TlsInfo $tls = null;

    /**
     * @var ?resource
     */
    private mixed $stream;

    private readonly Pacer $pacer;

    private ?Mutex $writeMutex = null;

    private bool $tlsWriteInterrupted = false;

    /**
     * Plaintext writes stop as soon as the handshake starts. A failed handshake closes the socket.
     */
    private bool $tlsStarted = false;

    /**
     * @param resource $stream
     * @param ?non-empty-string $host
     */
    private function __construct(
        mixed $stream,
        private readonly StreamWatcher $watcher,
        public readonly Address $localAddress,
        public readonly Address $remoteAddress,
        private readonly ?string $host,
        private readonly ?string $unixPeerPath,
    ) {
        $this->stream = $stream;
        $this->pacer = new Pacer(self::OPS_PER_TICK);
    }

    /**
     * Opens a new plaintext connection to this peer without a DNS lookup, even after close().
     * A subsequent TLS handshake on the new socket uses the original host name for verification.
     * Failure closes only the new attempt and leaves this socket unchanged.
     *
     * @throws ConnectFailed if the peer has no connectable address or the connection fails
     * @throws Cancelled if cancellation interrupts the connection wait
     * @throws \Throwable if a loop callback throws while waiting at top level
     */
    public function connectPeer(): self
    {
        $peer = $this->remoteAddress;

        if ($peer instanceof InetAddress) {
            return Internal\Connector::tcp([$peer->ip], $peer->port, noDelay: true, host: $this->host ?? $peer->ip);
        }

        $path = str_starts_with($peer->path, '/') ? $peer->path : $this->unixPeerPath;

        if ($path === null || $path === '') {
            throw new ConnectFailed('The peer has no connectable address.');
        }

        return Internal\Connector::unix($path);
    }

    /**
     * Reads that find bytes every time still yield to the event loop now and then,
     * so a peer that never pauses does not starve the other tasks.
     */
    protected function doRead(int $max): ?string
    {
        $this->pacer->pace();

        while (true) {
            $bytes = $this->readAvailable($max);

            if ($bytes !== null) {
                return $bytes === '' ? null : $bytes;
            }

            if (!$this->watcher->awaitReadable()) {
                throw new SocketClosed('The socket was closed while reading.');
            }
        }
    }

    /**
     * Waits for a possible peer shutdown without consuming bytes. A local close returns false.
     * TLS and backends without a distinct shutdown event wake on readability. Confirm with tryRead().
     *
     * @throws Cancelled if cancellation interrupts the wait
     */
    public function awaitReadHangUp(): bool
    {
        return $this->tls === null ? $this->watcher->awaitReadHangUp() : $this->watcher->awaitReadable();
    }

    /**
     * Observe possible peer shutdown without consuming any bytes. TLS and portable backends wake on readability.
     * The callback runs once. Closing the socket suppresses a pending callback.
     * Check for buffered TLS bytes with tryRead() before subscribing.
     *
     * @param callable(): void $callback a callback that must not suspend
     * @return \Closure(): void cancels pending delivery, even after readiness
     * @throws \LogicException if a callback is already pending
     * @throws SocketClosed if the socket is closed
     */
    public function onReadHangUp(callable $callback): \Closure
    {
        if ($this->isClosed) {
            throw new SocketClosed('Cannot observe a closed socket.');
        }

        return $this->tls === null ? $this->watcher->onReadHangUp($callback) : $this->watcher->onReadable($callback);
    }

    /**
     * Reads once without waiting. Returns null when the peer has no bytes ready.
     *
     * @param positive-int $max
     * @return ?non-empty-string
     * @throws ConcurrentRead if another read is in progress
     * @throws SocketClosed if the socket is closed
     * @throws UnexpectedEof if the peer has finished writing
     * @throws ReadFailed on a transport error
     */
    public function tryRead(int $max): ?string
    {
        if ($this->isReading) {
            throw new ConcurrentRead('A read is already in progress.');
        }

        $bytes = $this->readAvailable($max);

        if ($bytes === '') {
            throw new UnexpectedEof('The peer has closed the connection.');
        }

        return $bytes;
    }

    /**
     * Returns once every byte is handed to the OS.
     * Concurrent writes go one after another, in the order they came. Cancellation is checked when a write suspends.
     * Cancellation after a partial write or with a pending TLS record closes the socket.
     *
     * @throws SocketClosed if the socket is closed before or during a non-empty write
     * @throws WriteFailed on a transport error or after an interrupted partial TLS write
     * @throws Cancelled if cancellation interrupts the wait
     */
    public function write(string $bytes): void
    {
        if ($bytes !== '') {
            $this->writeBytes($bytes, partial: false);
        }
    }

    /**
     * Waits until the socket accepts some bytes and returns their count. The fast path can send without suspending
     * or checking cancellation. If cancelled with a pending TLS record, some bytes may already be committed.
     * The socket remains readable and rejects further non-empty writes.
     *
     * @param non-empty-string $bytes
     * @return positive-int
     * @throws SocketClosed if the socket is closed before or during the write
     * @throws WriteFailed on a transport error or after an interrupted partial TLS write
     * @throws Cancelled if cancellation interrupts the wait
     */
    public function writeSome(string $bytes): int
    {
        return $this->writeBytes($bytes, partial: true);
    }

    /**
     * Tries one plaintext write. Returns the bytes sent, or zero when a writer owns the socket, the pacer
     * would yield, or the peer has no room. During or after a TLS handshake it returns zero: write() and writeSome()
     * can keep ownership of the pending OpenSSL record until the retry.
     *
     * @return non-negative-int
     * @throws SocketClosed if the socket is closed
     * @throws WriteFailed on a transport error
     */
    public function tryWrite(string $bytes): int
    {
        if ($bytes === '') {
            return 0;
        }

        $stream = $this->stream ?? throw new SocketClosed('The socket is closed.');

        if ($this->writeMutex?->isLocked === true || $this->tlsStarted || !$this->pacer->tryPace()) {
            return 0;
        }

        return self::send($stream, $bytes);
    }

    /**
     * @return positive-int
     */
    private function writeBytes(string $bytes, bool $partial): int
    {
        if ($this->isClosed) {
            throw new SocketClosed('The socket is closed.');
        }

        $lock = $this->lockWriter();
        $written = 0;
        $tlsPending = false;

        try {
            if ($this->tlsWriteInterrupted && !$this->isClosed) {
                throw new WriteFailed('Cannot send more bytes after an interrupted TLS write.');
            }

            $this->pacer->pace();
            $stream = $this->stream ?? throw new SocketClosed('The socket was closed while writing.');

            // A short positive fwrite() can leave the next TLS record pending inside PHP's stream.
            // Finish the whole offered TLS slice before handing the socket to another writer.
            if ($partial && $this->tls !== null) {
                $bytes = substr($bytes, 0, self::TLS_WRITE_CHUNK);
            }

            $chunk = $bytes;
            $length = \strlen($bytes);

            while (true) {
                $sent = self::send($stream, $chunk);
                $written += $sent;

                if ($written > 0 && ($written === $length || ($partial && $this->tls === null))) {
                    return $written;
                }

                $tlsPending = $this->tls !== null;

                if ($sent === 0) {
                    $this->watcher->awaitWritable();
                    $stream = $this->stream ?? throw new SocketClosed('The socket was closed while writing.');
                } else {
                    $chunk = substr($bytes, $written, self::WRITE_CHUNK);
                }
            }
        } catch (\Throwable $error) {
            if (!$partial && ($written > 0 || $tlsPending)) {
                $this->close();
            } elseif ($tlsPending) {
                $this->tlsWriteInterrupted = true;
            }

            throw $error;
        }
    }

    private function lockWriter(): Lock
    {
        return ($this->writeMutex ??= new Mutex())->acquire();
    }

    /**
     * @param resource $stream
     * @return non-negative-int
     */
    private static function send(mixed $stream, string $bytes): int
    {
        error_clear_last();
        $sent = @fwrite($stream, $bytes);

        if ($sent === false || ($sent === 0 && error_get_last() !== null)) {
            throw new WriteFailed(lastError('Failed to write to the socket.'));
        }

        return $sent;
    }

    /**
     * Waits for pending writes and shuts down writes on this socket. The peer reads to the end of the stream,
     * and this socket can still read what the peer sends.
     * PHP cannot send a TLS close_notify without turning off TLS.
     *
     * @throws SocketClosed if the socket is closed
     * @throws \LogicException if TLS is enabled on the socket
     * @throws Cancelled if cancellation interrupts the wait
     */
    public function closeWrite(): void
    {
        if ($this->tls !== null) {
            throw new \LogicException('A TLS socket cannot be half-closed.');
        }

        $lock = $this->lockWriter();
        $stream = $this->stream ?? throw new SocketClosed('The socket is closed.');
        stream_socket_shutdown($stream, STREAM_SHUT_WR);
    }

    /**
     * Performs the TLS handshake. Call it right after {@see Socket::connect()} or {@see SocketListener::accept()},
     * or once a plaintext protocol has agreed to switch (STARTTLS, the SSLRequest of Postgres).
     * Nothing else may read or write meanwhile.
     *
     * Bound it with `timeout()`: a peer that never answers holds it forever. A handshake that fails or is cancelled
     * closes the socket, since it cannot go on half-way.
     *
     * @throws TlsFailed if the handshake fails
     * @throws SocketClosed if the socket is closed
     * @throws \LogicException if TLS is already enabled or being enabled, or another fiber reads or writes
     * @throws Cancelled if the handshake is cancelled, which closes the socket
     */
    public function enableTls(ClientTls|ServerTls $tls): void
    {
        $stream = $this->stream ?? throw new SocketClosed('The socket is closed.');

        if ($this->tls !== null) {
            throw new \LogicException('TLS is already enabled.');
        }

        if ($this->tlsStarted) {
            throw new \LogicException('TLS is already being enabled.');
        }

        if ($this->isReading || $this->writeMutex?->isLocked === true) {
            throw new \LogicException('TLS cannot be enabled while another fiber reads or writes.');
        }

        $context = $tls instanceof ClientTls
            ? Internal\TlsContext::forClient($tls, $this->host)
            : Internal\TlsContext::forServer($tls);

        stream_context_set_options($stream, ['ssl' => $context->options]);
        $this->tlsStarted = true;

        try {
            while (true) {
                error_clear_last();
                $done = @stream_socket_enable_crypto($stream, enable: true, crypto_method: $context->method);

                if ($done === true) {
                    break;
                }

                if ($done === false) {
                    throw new TlsFailed('TLS handshake failed: ' . lastError('the peer has closed the connection.'));
                }

                // Checked after the handshake has consumed what has arrived: an alert before the end is reported.
                if (feof($stream)) {
                    throw new TlsFailed('TLS handshake failed: the peer has closed the connection.');
                }

                $this->watcher->awaitReadable();
                $stream = $this->stream ?? throw new SocketClosed('The socket was closed during the TLS handshake.');
            }
        } catch (\Throwable $error) {
            $this->close();

            throw $error;
        }

        $this->tls = self::readTlsInfo($stream, $context->capturesPeerCertificate);
    }

    /**
     * Closes the socket and asks TCP to discard queued output, including on TLS connections.
     * The peer can still read bytes it has already received. Unix sockets and TCP sockets where
     * a reset is unavailable close normally.
     *
     * Like {@see close()}, this has no effect on a socket that is already closed.
     */
    public function abort(): void
    {
        $stream = $this->stream;

        try {
            if ($stream === null || !$this->localAddress instanceof InetAddress) {
                return;
            }

            if (!\function_exists('socket_import_stream')) {
                return;
            }

            if (!\function_exists('socket_set_option')) {
                return;
            }

            if ($this->tls !== null) {
                // PHP cannot import an active TLS stream. Never use the plaintext stream for I/O.
                @stream_socket_enable_crypto($stream, enable: false);
            }

            $socket = @socket_import_stream($stream);

            if ($socket !== false) {
                // Any nonzero l_onoff enables SO_LINGER.
                @socket_set_option($socket, SOL_SOCKET, SO_LINGER, [
                    'l_onoff' => /* @infection-ignore IncrementInteger */ 1,
                    'l_linger' => 0,
                ]);
            }
        } finally {
            $this->close();
        }
    }

    /**
     * Closes the socket immediately.
     */
    public function close(): void
    {
        $stream = $this->stream;

        if ($stream === null) {
            return;
        }

        $this->stream = null;

        try {
            $this->watcher->close();
        } finally {
            @fclose($stream);
        }
    }

    /**
     * @param resource $stream after a successful handshake, before anything can suspend
     * @param bool $captured whether the handshake was sure to capture the peer certificate:
     *     otherwise the one in the context may be of another connection to the same server
     */
    private static function readTlsInfo(mixed $stream, bool $captured): TlsInfo
    {
        $crypto = stream_get_meta_data($stream)['crypto'] ?? [];
        $ssl = $captured ? stream_context_get_options($stream)['ssl'] ?? null : null;
        $peerCertificate = \is_array($ssl) ? $ssl['peer_certificate'] ?? null : null;

        return new TlsInfo(
            protocol: $crypto['protocol'] ?? '',
            cipher: $crypto['cipher_name'] ?? '',
            alpnProtocol: $crypto['alpn_protocol'] ?? null,
            peerCertificate: $peerCertificate instanceof \OpenSSLCertificate ? $peerCertificate : null,
        );
    }

    /**
     * @param positive-int $max
     * @return ?string null while waiting for bytes, an empty string at EOF
     */
    private function readAvailable(int $max): ?string
    {
        $stream = $this->stream ?? throw new SocketClosed('The socket is closed.');

        // Read first, wait only if there is nothing:
        // TLS keeps decrypted bytes where the event loop does not see them.
        error_clear_last();
        $bytes = @fread($stream, min($max, self::MAX_READ));

        if ($bytes !== '' && $bytes !== false) {
            return $bytes;
        }

        if ($bytes === false) {
            // PHP raises no error for a reset of a plain socket, only TLS has its own messages.
            throw new ReadFailed(lastError('The connection is broken: reset by the peer or timed out.'));
        }

        return feof($stream) ? '' : null;
    }
}
