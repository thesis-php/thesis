<?php

declare(strict_types=1);

namespace Thesis\Kafka\Testing;

use Thesis\Async\Group;
use Thesis\Io\IoException;
use Thesis\Kafka\Config\Endpoint;
use Thesis\Net\InetAddress;
use Thesis\Net\Socket;
use Thesis\Net\SocketListener;

/**
 * A TCP server in the test process that plays a broken broker. It accepts
 * connections and then closes them, stalls, sends garbage, sends a bad
 * varint, or sends an unknown error code, as its {@see PeerFault} says. It
 * does not speak the Kafka protocol, except for fixed ApiVersions answers:
 * it checks only how the client reacts to a broken peer. Create it with
 * {@see Kafka::brokenPeer()}.
 *
 * @internal
 */
final class BrokenPeer
{
    /**
     * The garbage after the frame length. It is much larger than the memory
     * margin of a test, so a client that keeps it is easy to see.
     */
    public const int GARBAGE_BYTES = 32 * 1024 * 1024;
    private const int GARBAGE_CHUNK_BYTES = 1024 * 1024;

    /**
     * The frame length that {@see PeerFault::Garbage} announces: 2 GiB.
     */
    private const int GARBAGE_FRAME_LENGTH = 2 * 1024 * 1024 * 1024;
    private const int READ_BYTES = 64 * 1024;

    /**
     * The body of an ApiVersions v4 response: no error, one key
     * (FindCoordinator, versions 3 to 4), no throttle, no tagged fields.
     * FindCoordinator v3 and later has a flexible response header, so the
     * client reads a varint first.
     */
    private const string API_VERSIONS_BODY = "\x00\x00\x02\x00\x0A\x00\x03\x00\x04\x00\x00\x00\x00\x00\x00";

    /**
     * The body of an ApiVersions v4 response: the error code 9999, no keys,
     * no throttle, no tagged fields.
     */
    private const string UNKNOWN_ERROR_BODY = "\x27\x0F\x01\x00\x00\x00\x00\x00";

    /**
     * Listens on 127.0.0.1 and accepts connections in a daemon of $group. The connections are served
     * by daemons of $group too, so the peer works until it is closed or the group ends.
     */
    public static function start(Group $group, PeerFault $fault): self
    {
        $listener = SocketListener::listen('127.0.0.1', 0);
        $address = $listener->address;
        \assert($address instanceof InetAddress && $address->port > 0);

        $peer = new self($group, $listener, $fault, new Endpoint('127.0.0.1', $address->port));
        $group->daemon($peer->accept(...), label: "kafka test broken peer {$peer->endpoint}");

        return $peer;
    }

    /**
     * The number of connections that the peer has accepted.
     */
    public private(set) int $accepted = 0;

    /**
     * The number of accepted connections that the client has not closed yet.
     */
    public int $openConnections {
        get => \count($this->open);
    }

    /**
     * @var \SplObjectStorage<Socket, null>
     */
    private \SplObjectStorage $open;

    private function __construct(
        private readonly Group $group,
        private readonly SocketListener $listener,
        private readonly PeerFault $fault,
        public readonly Endpoint $endpoint,
    ) {
        $this->open = new \SplObjectStorage();
    }

    /**
     * Closes the listener and every open connection.
     */
    public function close(): void
    {
        $this->listener->close();
        $open = $this->open;
        $this->open = new \SplObjectStorage();

        foreach ($open as $socket) {
            $socket->close();
        }
    }

    private function accept(): void
    {
        while (null !== $client = $this->listener->accept()) {
            ++$this->accepted;

            if ($this->fault === PeerFault::Close) {
                $client->close();

                continue;
            }

            $this->open->offsetSet($client);
            $this->group->daemon(
                fn() => $this->serve($client),
                label: "kafka test broken peer connection {$this->accepted}",
            );
        }
    }

    private function serve(Socket $client): void
    {
        try {
            if ($this->fault === PeerFault::Garbage) {
                self::sendGarbage($client);
            }

            $bodies = match ($this->fault) {
                PeerFault::Close, PeerFault::Stall, PeerFault::Garbage => null,
                PeerFault::CutVarint => [self::API_VERSIONS_BODY, "\x80"],
                PeerFault::LongVarint => [self::API_VERSIONS_BODY, str_repeat("\xFF", 10) . "\x01"],
                PeerFault::UnknownErrorCode => [self::UNKNOWN_ERROR_BODY, self::UNKNOWN_ERROR_BODY],
            };

            if ($bodies !== null) {
                self::answer($client, ...$bodies);
            }

            // Read until the client closes the connection, so the peer knows when it is gone.
            while ($client->read(self::READ_BYTES) !== null);
        } catch (IoException) {
            // The client has closed the connection.
        } finally {
            $client->close();
            $this->open->offsetUnset($client);
        }
    }

    /**
     * Answers the first bytes of the client with a frame length of 2 GiB and garbage.
     */
    private static function sendGarbage(Socket $client): void
    {
        if ($client->read(self::READ_BYTES) === null) {
            return;
        }

        $client->write(pack('N', self::GARBAGE_FRAME_LENGTH));
        $chunk = str_repeat("\xFF", self::GARBAGE_CHUNK_BYTES);

        for ($written = 0; $written < self::GARBAGE_BYTES; $written += self::GARBAGE_CHUNK_BYTES) {
            $client->write($chunk);
        }
    }

    /**
     * Answers the first request with the first body and every next request
     * with the next body, until the client closes the connection.
     */
    private static function answer(Socket $client, string $firstBody, string $nextBody): void
    {
        $buffer = '';
        $answered = 0;

        while (null !== $chunk = $client->read(self::READ_BYTES)) {
            $buffer .= $chunk;

            // A request frame: length, api key, api version, correlation id.
            while (\strlen($buffer) >= 12) {
                /** @var array{1: int} */
                $length = unpack('N', $buffer);

                if (\strlen($buffer) < 4 + $length[1]) {
                    break;
                }

                $body = $answered++ === 0 ? $firstBody : $nextBody;
                $client->write(pack('N', 4 + \strlen($body)) . substr($buffer, 8, 4) . $body);
                $buffer = substr($buffer, 4 + $length[1]);
            }
        }
    }
}
