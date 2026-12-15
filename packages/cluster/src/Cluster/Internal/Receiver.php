<?php

declare(strict_types=1);

namespace Thesis\Cluster\Internal;

use Thesis\Async\Deferred;
use Thesis\Net\Acceptor;
use Thesis\Net\InetAddress;
use Thesis\Net\Socket;
use Thesis\Net\SocketChannel;

/**
 * @internal
 */
final class Receiver implements Acceptor
{
    public bool $isClosed {
        get => $this->closed->isDone;
    }

    /**
     * @var Deferred<null>
     */
    private readonly Deferred $closed;

    public function __construct(
        public readonly InetAddress $address,
        private readonly SocketChannel $channel,
    ) {
        $this->closed = new Deferred();
    }

    public function accept(): ?Socket
    {
        $socket = $this->channel->receive();

        if ($socket === null) {
            $this->close();
        }

        return $socket;
    }

    public function awaitClose(): void
    {
        $this->closed->await();
    }

    public function close(): void
    {
        if (!$this->isClosed) {
            $this->channel->close();
            $this->closed->complete(null);
        }
    }

    private function __clone() {}
}
