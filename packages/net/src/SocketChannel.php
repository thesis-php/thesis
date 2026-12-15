<?php

declare(strict_types=1);

namespace Thesis\Net;

use Thesis\Async\Pacer;
use Thesis\Async\StreamWatcher;
use Thesis\Io\Closer;
use Thesis\Io\ReadFailed;
use Thesis\Io\WriteFailed;
use function Thesis\Net\Internal\lastError;

/**
 * Passes TCP connections over a private Unix socket. Requires ext-sockets.
 *
 * @api
 */
final class SocketChannel implements Closer
{
    private readonly StreamWatcher $watcher;

    private readonly Pacer $pacer;

    private ?\Socket $channel;

    /**
     * @param resource $stream a connected Unix stream socket, owned from now on
     * @param (\Closure(): void)|null $onClose called once when each received socket closes or is released.
     *        The callback must neither suspend nor throw.
     * @throws \TypeError if the stream is not a connected Unix stream socket
     */
    public function __construct(
        private readonly mixed $stream,
        private readonly ?\Closure $onClose = null,
    ) {
        $channel = @socket_import_stream($stream);

        if ($channel === false
            || !@socket_getpeername($channel, $address, $port)
            || $port !== null
            || @socket_get_option($channel, SOL_SOCKET, SO_TYPE) !== SOCK_STREAM
        ) {
            throw new \TypeError('Expected a Unix socket stream.');
        }

        $this->channel = $channel;
        // recvmsg never reads through PHP's buffer. Level reads add a scan of all watchers on every poll.
        // @infection-ignore TrueValue
        $this->watcher = new StreamWatcher($stream, unbuffered: true);
        $this->pacer = new Pacer(16);
    }

    /**
     * Pass a newly accepted TCP connection before reading, writing or starting TLS.
     * Close the local copy after sending. A cancelled send transfers nothing.
     *
     * @throws SocketClosed if the channel or socket is closed
     * @throws \LogicException if the socket uses TLS or is a Unix socket
     * @throws WriteFailed if the transfer fails
     */
    public function send(Socket $socket): void
    {
        $this->pacer->pace();

        while (true) {
            $channel = $this->channel ?? throw new SocketClosed('The socket channel is closed.');
            $client = $socket->streamForTransfer();
            // sendmsg reports the OS error in its own warning on failure.
            // @infection-ignore FunctionCallRemoval
            error_clear_last();
            $sent = @socket_sendmsg($channel, [
                'iov' => ['F'],
                'control' => [['level' => SOL_SOCKET, 'type' => SCM_RIGHTS, 'data' => [$client]]],
            ], MSG_DONTWAIT | MSG_NOSIGNAL);

            if ($sent === 1) {
                return;
            }

            // PHP's sendmsg and recvmsg set the global error, not the socket's error.
            $error = socket_last_error();

            if ($error === SOCKET_EINTR) {
                continue;
            }

            if (!\in_array($error, [SOCKET_EAGAIN, SOCKET_EWOULDBLOCK], true)) {
                throw new WriteFailed(lastError('Failed to pass a socket.'));
            }
            $this->watcher->awaitWritable();
        }
    }

    /**
     * Returns the next socket, or null on EOF or local close.
     * A cancelled receive takes no socket.
     *
     * @throws ReadFailed if the transfer fails or the peer sends a malformed message
     */
    public function receive(): ?Socket
    {
        $this->pacer->pace();

        while ($this->channel !== null) {
            // Padding can already fit two descriptors. Check the count even when nothing was truncated.
            $space = socket_cmsg_space(SOL_SOCKET, SCM_RIGHTS, /* @infection-ignore IncrementInteger */ 1);
            $message = ['controllen' => $space, 'buffer_size' => 1];
            // recvmsg reports the OS error in its own warning on failure.
            // @infection-ignore FunctionCallRemoval
            error_clear_last();
            $length = @socket_recvmsg($this->channel, $message, MSG_DONTWAIT);

            if ($length === false) {
                $error = socket_last_error();

                if ($error === SOCKET_EINTR) {
                    continue;
                }

                if (!\in_array($error, [SOCKET_EAGAIN, SOCKET_EWOULDBLOCK], true)) {
                    throw new ReadFailed(lastError('Failed to receive a socket.'));
                }
                $this->watcher->awaitReadable();

                continue;
            }

            if ($length === 0) {
                return null;
            }

            /** @var array{flags: int, control: list<array{data: list<mixed>}>} $message */
            if (($message['flags'] & MSG_CTRUNC) !== 0) {
                throw new ReadFailed('The socket transfer was truncated.');
            }

            $data = $message['control'][0]['data'] ?? [];
            $socket = $data[0] ?? null;

            // A reset can make the peer address unavailable between accept and handoff.
            if (\count($data) !== 1
                || !$socket instanceof \Socket
                || !@socket_getsockname($socket, $address, $port)
                || $port === null
                || @socket_get_option($socket, SOL_SOCKET, SO_TYPE) !== SOCK_STREAM
            ) {
                throw new ReadFailed('Expected one TCP socket.');
            }
            $client = @socket_export_stream($socket);

            if ($client === false) {
                throw new ReadFailed('Failed to open the received socket.');
            }

            return Socket::create($client, unix: false, onClose: $this->onClose);
        }

        return null;
    }

    public function close(): void
    {
        if ($this->channel !== null) {
            $this->channel = null;
            $this->watcher->close();
            @fclose($this->stream);
        }
    }

    private function __clone() {}
}
