<?php

declare(strict_types=1);

namespace Thesis\Net;

use Thesis\Io\Closer;
use Thesis\Io\IoException;

/**
 * A source of connected sockets. Closing it leaves accepted sockets open.
 *
 * @api
 */
interface Acceptor extends Closer
{
    /**
     * The address clients connect to, including the port chosen by the OS.
     */
    public Address $address { get; }

    public bool $isClosed { get; }

    /**
     * Waits for the next connection. Returns null on close, including during a pending accept.
     * Start TLS with {@see Socket::enableTls()} in the connection's own task after accepting
     * so a slow client cannot hold up other connections.
     *
     *     while (null !== $socket = $server->accept()) {
     *         $group->task(static fn() => handle($socket));
     *     }
     *
     * @throws IoException if receiving the next connection fails
     */
    public function accept(): ?Socket;

    /**
     * Waits for shutdown without accepting any connections. Returns immediately if already closed.
     */
    public function awaitClose(): void;
}
