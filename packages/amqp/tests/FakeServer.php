<?php

declare(strict_types=1);

namespace Thesis\Amqp;

use Thesis\Net\InetAddress;
use Thesis\Net\SocketListener;
use Time\Duration;
use const Thesis\Time\ZERO_DURATION;

/**
 * A broker on a free local port that does what a test tells it: each accepted connection is a {@see FakePeer}.
 */
final readonly class FakeServer
{
    public static function listen(): self
    {
        return new self(SocketListener::listen('127.0.0.1', 0));
    }

    private function __construct(
        private SocketListener $listener,
    ) {}

    public function config(bool $reconnect = false, Duration $heartbeat = ZERO_DURATION): Config
    {
        $address = $this->listener->address;
        \assert($address instanceof InetAddress);

        return new Config(
            hosts: ["127.0.0.1:{$address->port}"],
            heartbeat: $heartbeat,
            reconnect: $reconnect,
        );
    }

    public function accept(): FakePeer
    {
        $socket = $this->listener->accept();
        \assert($socket !== null);

        return new FakePeer($socket);
    }

    public function close(): void
    {
        $this->listener->close();
    }
}
