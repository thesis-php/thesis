<?php

declare(strict_types=1);

namespace Thesis\Net;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Io\ReadFailed;
use Thesis\Io\WriteFailed;
use function Thesis\Async\checkpoint;
use function Thesis\Async\onTimer;
use function Thesis\Async\timeout;
use function Thesis\Async\timeoutOr;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class SocketChannelTest
{
    public function reportsEachReceivedSocketOnceAtLocalClose(): void
    {
        $closed = 0;
        [$sender, $receiver] = self::pair(static function () use (&$closed) {
            ++$closed;
        });
        [$client, $server] = tcpPair();
        $sender->send($server);
        $server->close();
        $first = $receiver->receive();
        Assert::instanceOf($first, Socket::class);

        [$otherClient, $otherServer] = tcpPair();
        $sender->send($otherServer);
        $otherServer->close();
        $second = $receiver->receive();
        Assert::instanceOf($second, Socket::class);
        $receiver->close();
        $sender->close();
        $first->closeWrite();
        Assert::null($client->read(1));
        $client->close();
        Assert::null($first->read(1));
        Assert::same($closed, 0);

        $first->close();
        Assert::same($closed, 1);
        $first->close();
        unset($first);

        $alias = $second;
        unset($second);
        Assert::same($closed, 1);
        unset($alias);
        Assert::same($closed, 2);
        Assert::null($otherClient->read(1));
    }

    public function reportsNothingWhenReceiveReturnsNoSocket(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        \assert(isset($pair[0], $pair[1]));
        $closed = 0;
        $receiver = new SocketChannel($pair[1], onClose: static function () use (&$closed) {
            ++$closed;
        });

        Assert::same(timeoutOr(ms(10), $receiver->receive(...), default: 'cancelled'), 'cancelled');
        fwrite($pair[0], 'F');
        Assert::instanceOf(thrown($receiver->receive(...)), ReadFailed::class);
        fclose($pair[0]);
        Assert::null($receiver->receive());
        $receiver->close();
        Assert::null($receiver->receive());
        unset($receiver);
        Assert::same($closed, 0);
    }

    public function passesTcpConnectionsWithoutReadingTheirBytes(): void
    {
        [$sender, $receiver] = self::pair();
        [$client, $server] = tcpPair();
        $client->write('hello');
        $sender->send($server);
        Assert::false($server->isClosed);
        $server->close();
        $sender->close();

        $received = $receiver->receive();
        Assert::instanceOf($received, Socket::class);
        Assert::equals($received->localAddress, $server->localAddress);
        Assert::equals($received->remoteAddress, $server->remoteAddress);
        Assert::true(noDelay($received));
        Assert::null($receiver->receive());
        $receiver->close();

        Assert::same(readExactly($received, 5), 'hello');
        $received->write('ok');
        Assert::same(readExactly($client, 2), 'ok');
        $received->close();
        Assert::null($client->read(1));
    }

    public function startsTlsAfterHandoff(): void
    {
        [$sender, $receiver] = self::pair();
        [$client, $server] = tcpPair();
        $sender->send($server);
        $server->close();
        $received = $receiver->receive();
        Assert::instanceOf($received, Socket::class);
        $cert = certificate('worker.test');
        $defaults = stream_context_get_options(stream_context_get_default());

        timeout(sec(2), static function (Group $group) use ($received, $client, $cert) {
            $group->task(static fn() => $client->enableTls(new ClientTls(caFile: $cert->certFile)));
            $received->enableTls(new ServerTls(certificate: $cert));
        });

        Assert::same(exchange($client, $received, 'request', 'response'), ['request', 'response']);
        Assert::same(stream_context_get_options(stream_context_get_default()), $defaults);
        Assert::instanceOf(thrown(static fn() => $sender->send($received)), \LogicException::class);
    }

    public function rejectsFilesAndInternetSocketsAsChannels(): void
    {
        $file = tmpfile();
        \assert($file !== false);
        Assert::instanceOf(thrown(static fn() => new SocketChannel($file)), \TypeError::class);
        fclose($file);
        $udp = stream_socket_server('udp://127.0.0.1:0', flags: STREAM_SERVER_BIND);
        \assert($udp !== false);
        Assert::instanceOf(thrown(static fn() => new SocketChannel($udp)), \TypeError::class);
        fclose($udp);
        [$client, $server] = tcpPair();
        $tcp = $server->streamForTransfer();
        Assert::instanceOf(thrown(static fn() => new SocketChannel($tcp)), \TypeError::class);
        $server->close();
        $client->close();
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, 0);
        \assert(\is_array($pair) && isset($pair[0]));
        Assert::instanceOf(thrown(static fn() => new SocketChannel($pair[0])), \TypeError::class);
    }

    public function rejectsUnixAndClosedSockets(): void
    {
        [$sender, $receiver] = self::pair();
        [$socket, $peer] = socketPair();
        Assert::instanceOf(thrown(static fn() => $sender->send($socket)), \LogicException::class);
        $socket->close();
        Assert::instanceOf(thrown(static fn() => $sender->send($socket)), SocketClosed::class);
        $peer->close();
        $sender->close();
        Assert::null($receiver->receive());
    }

    public function closingEitherEndWakesAReceiver(): void
    {
        foreach ([0, 1] as $end) {
            $pair = self::pair();
            timeout(sec(1), static function (Group $group) use ($pair, $end) {
                $pending = $group->task($pair[1]->receive(...));
                checkpoint();
                Assert::false($pending->isDone);
                $pair[$end]->close();
                $pair[$end]->close();
                Assert::null($pending->await());
                Assert::null($pair[1]->receive());
            });
        }
    }

    public function cancelledReceiveLeavesTheNextSocketForTheNextCall(): void
    {
        [$sender, $receiver] = self::pair();
        [$client, $server] = tcpPair();
        Assert::same(timeoutOr(ms(10), $receiver->receive(...), default: 'cancelled'), 'cancelled');

        timeout(sec(1), static function (Group $group) use ($sender, $receiver, $server, $client) {
            $pending = $group->task($receiver->receive(...));
            checkpoint();
            Assert::false($pending->isDone);
            $sender->send($server);
            $server->close();
            $received = $pending->await();
            Assert::instanceOf($received, Socket::class);
            Assert::same(exchange($client, $received, 'a', 'b'), ['a', 'b']);
        });
    }

    public function sendReportsLocalAndRemoteClose(): void
    {
        [$sender, $receiver] = self::pair();
        [$client, $server] = tcpPair();
        $receiver->close();
        Assert::instanceOf(thrown(static fn() => $sender->send($server)), WriteFailed::class);
        $sender->close();
        Assert::instanceOf(thrown(static fn() => $sender->send($server)), SocketClosed::class);
        Assert::same(exchange($client, $server, 'a', 'b'), ['a', 'b']);
    }

    public function fullChannelWaitsForSpaceOrClose(): void
    {
        foreach ([true, false] as $close) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            \assert(\is_array($pair) && isset($pair[0], $pair[1]));
            stream_set_blocking($pair[0], false);
            stream_set_blocking($pair[1], false);
            $bytes = str_repeat('x', 65_536);

            while (fwrite($pair[0], $bytes) > 0);
            stream_set_blocking($pair[0], true);
            $sender = new SocketChannel($pair[0]);
            [$client, $server] = tcpPair();
            $send = static fn() => $sender->send($server);
            Assert::same(timeoutOr(ms(10), $send, default: 'cancelled'), 'cancelled');

            timeout(sec(1), static function (Group $group) use ($close, $sender, $pair, $send, $client) {
                $pending = $group->task(static fn() => $close ? thrown($send) : $send());
                checkpoint();
                Assert::false($pending->isDone);

                if ($close) {
                    $sender->close();
                    Assert::instanceOf($pending->await(), SocketClosed::class);
                } else {
                    while (fread($pair[1], 65_536) !== '');
                    $pending->await();
                    $received = new SocketChannel($pair[1])->receive();
                    Assert::instanceOf($received, Socket::class);
                    Assert::same(exchange($client, $received, 'a', 'b'), ['a', 'b']);
                }
            });
        }
    }

    public function rejectsMissingAndExtraDescriptors(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));
        $receiver = new SocketChannel($pair[1]);
        $sender = socket_import_stream($pair[0]);
        \assert($sender !== false);

        [$client, $server] = tcpPair();
        $tcp = $server->streamForTransfer();
        fwrite($pair[0], 'F');
        socket_sendmsg($sender, [
            'iov' => ['F'],
            'control' => [['level' => SOL_SOCKET, 'type' => SCM_RIGHTS, 'data' => [$tcp]]],
        ], 0);
        Assert::instanceOf(thrown($receiver->receive(...)), ReadFailed::class);
        $received = $receiver->receive();
        Assert::instanceOf($received, Socket::class);
        Assert::same(exchange($client, $received, 'a', 'b'), ['a', 'b']);

        foreach ([[$sender], [$tcp, $tcp], [$tcp, $tcp, $tcp]] as $data) {
            socket_sendmsg($sender, [
                'iov' => ['F'],
                'control' => [['level' => SOL_SOCKET, 'type' => SCM_RIGHTS, 'data' => $data]],
            ], 0);
            $error = thrown($receiver->receive(...));
            Assert::instanceOf($error, ReadFailed::class);

            if (\count($data) === 3) {
                Assert::string($error->getMessage())->contains('truncated');
            }
        }
    }

    public function yieldsBeforeTheSeventeenthSendAndReceive(): void
    {
        [$sender, $receiver] = self::pair();
        [$client, $server] = tcpPair();

        foreach ([true, false] as $sending) {
            $operations = 0;
            $beforeYield = null;
            onTimer(ZERO_DURATION, static function () use (&$operations, &$beforeYield) {
                $beforeYield = $operations;
            });

            for (; $operations < 17; ++$operations) {
                if ($sending) {
                    $sender->send($server);
                } else {
                    $received = $receiver->receive();
                    Assert::instanceOf($received, Socket::class);
                    $received->close();
                }
            }
            Assert::same($beforeYield, 16);
        }
        $server->close();
        Assert::null($client->read(1));
    }

    /**
     * @param (\Closure(): void)|null $onClose
     * @return array{SocketChannel, SocketChannel}
     */
    private static function pair(?\Closure $onClose = null): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));

        return [new SocketChannel($pair[0]), new SocketChannel($pair[1], onClose: $onClose)];
    }
}
