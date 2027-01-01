<?php

declare(strict_types=1);

namespace Thesis\Kafka\Testing;

use Thesis\Async\Group;
use Thesis\Io\IoException;
use Thesis\Kafka\Config\Endpoint;
use Thesis\Kafka\Protocol\Generated\ApiKey;
use Thesis\Net\InetAddress;
use Thesis\Net\Socket;
use Thesis\Net\SocketListener;
use Time\Duration;
use function Thesis\Async\delay;

/**
 * A TCP proxy in the test process. It copies bytes between the client and a
 * real broker and counts Produce frames on request. A test calls
 * {@see disconnect()} to make the broker unreachable for the client,
 * {@see reconnect()} to make it reachable again,
 * {@see drop()} to close the open connections, {@see stall()} to make the
 * open connections silent, {@see silence()} to make also the new connections
 * silent, {@see endSilence()} to end it, or {@see delayAnswers()} to make the
 * broker slow.
 * Create it with {@see Kafka::proxy()}.
 *
 * @internal
 */
final class Proxy
{
    private const int READ_BYTES = 64 * 1024;

    /**
     * Listens on 127.0.0.1 and accepts connections in a daemon of $group. The connections are served
     * by daemons of $group too, so the proxy works until it is closed or the group ends.
     *
     * @param int<0, 65535> $port 0 is a free port
     */
    public static function start(Group $group, Endpoint $upstream, int $port = 0): self
    {
        $listener = SocketListener::listen('127.0.0.1', $port);
        $address = $listener->address;
        \assert($address instanceof InetAddress && $address->port > 0);

        $proxy = new self($group, $listener, $upstream, new Endpoint('127.0.0.1', $address->port));
        $group->daemon($proxy->accept(...), label: "kafka test proxy {$proxy->endpoint}");

        return $proxy;
    }

    /**
     * The number of client connections that the proxy has accepted.
     */
    public private(set) int $accepted = 0;

    public private(set) int $requestBytes = 0;

    public bool $countProduceRequests = false;

    public private(set) int $produceRequests = 0;

    /**
     * The number of client connections that are open: neither the client nor the proxy has closed them.
     */
    public int $openConnections {
        get => \count($this->clients);
    }

    /**
     * The sockets of the open connections, to the client and to the broker.
     *
     * @var \SplObjectStorage<Socket, null>
     */
    private \SplObjectStorage $sockets;

    /**
     * The sockets to the clients whose connections are open.
     *
     * @var \SplObjectStorage<Socket, null>
     */
    private readonly \SplObjectStorage $clients;

    /**
     * The sockets whose bytes the proxy drops.
     *
     * @var \SplObjectStorage<Socket, null>
     */
    private readonly \SplObjectStorage $stalled;

    private bool $disconnected = false;

    private bool $silent = false;

    private ?Duration $answerDelay = null;

    private function __construct(
        private readonly Group $group,
        private readonly SocketListener $listener,
        private readonly Endpoint $upstream,
        public readonly Endpoint $endpoint,
    ) {
        $this->sockets = new \SplObjectStorage();
        $this->clients = new \SplObjectStorage();
        $this->stalled = new \SplObjectStorage();
    }

    /**
     * Closes every open connection. After this call the proxy accepts a new
     * connection and closes it at once, so the client fails fast.
     */
    public function disconnect(): void
    {
        $this->disconnected = true;
        $this->drop();
    }

    /**
     * Undoes {@see disconnect()}: new connections reach the broker again.
     */
    public function reconnect(): void
    {
        $this->disconnected = false;
    }

    /**
     * Closes every open connection. New connections work as before.
     */
    public function drop(): void
    {
        $sockets = $this->sockets;
        $this->sockets = new \SplObjectStorage();

        foreach ($sockets as $socket) {
            $socket->close();
        }
    }

    /**
     * Stops copying bytes on every open connection. The connections stay
     * open, so for the client the broker is alive but never answers.
     * New connections work as before.
     */
    public function stall(): void
    {
        foreach ($this->sockets as $socket) {
            $this->stalled->offsetSet($socket);
        }
    }

    /**
     * Stops copying bytes on every open connection and on every new one.
     * The proxy still accepts connections, but the broker never answers.
     */
    public function silence(): void
    {
        $this->silent = true;
        $this->stall();
    }

    /**
     * Undoes {@see silence()}: new connections work again. The proxy closes
     * the open connections, because it has dropped bytes of them.
     */
    public function endSilence(): void
    {
        $this->silent = false;
        $this->drop();
    }

    /**
     * Each answer of the broker reaches the client this much later.
     */
    public function delayAnswers(Duration $delay): void
    {
        $this->answerDelay = $delay;
    }

    /**
     * Closes the listener and every open connection.
     */
    public function close(): void
    {
        $this->listener->close();
        $this->disconnect();
    }

    private function accept(): void
    {
        while (null !== $client = $this->listener->accept()) {
            ++$this->accepted;

            if ($this->disconnected) {
                $client->close();

                continue;
            }

            $this->sockets->offsetSet($client);
            $this->clients->offsetSet($client);
            $this->group->daemon(fn() => $this->serve($client), label: "kafka test proxy connection {$this->accepted}");
        }
    }

    private function serve(Socket $client): void
    {
        try {
            $broker = Socket::connect($this->upstream->host, $this->upstream->port);
        } catch (IoException) {
            $client->close();
            $this->forget($client);

            return;
        }

        $this->sockets->offsetSet($broker);

        if ($this->silent || $this->stalled->offsetExists($client)) {
            $this->stalled->offsetSet($client);
            $this->stalled->offsetSet($broker);
        }

        $this->group->daemon(fn() => $this->copy($broker, $client, answers: true));
        $this->copy($client, $broker, answers: false);
    }

    /**
     * Copies the bytes until one side closes, then closes both sides.
     *
     * @param bool $answers the bytes go from the broker to the client
     */
    private function copy(Socket $from, Socket $to, bool $answers): void
    {
        $bytes = '';

        try {
            while (null !== $chunk = $from->read(self::READ_BYTES)) {
                if (!$answers) {
                    $this->requestBytes += \strlen($chunk);

                    if ($this->countProduceRequests) {
                        $bytes .= $chunk;

                        while (\strlen($bytes) >= 6) {
                            /** @var array{length: int, key: int} */
                            $header = unpack('Nlength/nkey', $bytes);
                            $size = 4 + $header['length'];

                            if (\strlen($bytes) < $size) {
                                break;
                            }

                            if ($header['key'] === ApiKey::Produce->value) {
                                ++$this->produceRequests;
                            }

                            $bytes = substr($bytes, $size);
                        }
                    }
                }

                if ($answers && $this->answerDelay !== null) {
                    delay($this->answerDelay);
                }

                if (!$this->stalled->offsetExists($from)) {
                    $to->write($chunk);
                }
            }
        } catch (IoException) {
            // One side is gone. Closing both sides below is enough.
        } finally {
            $from->close();
            $to->close();
            $this->forget($from);
            $this->forget($to);
        }
    }

    private function forget(Socket $socket): void
    {
        $this->sockets->offsetUnset($socket);
        $this->clients->offsetUnset($socket);
        $this->stalled->offsetUnset($socket);
    }
}
