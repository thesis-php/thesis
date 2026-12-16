<?php

declare(strict_types=1);

namespace Thesis\Net;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Io\ConcurrentRead;
use Thesis\Io\ReadFailed;
use Thesis\Io\WriteFailed;
use function Thesis\Async\async;
use function Thesis\Async\delay;
use function Thesis\Async\onTimer;
use function Thesis\Async\timeout;
use function Thesis\Async\timeoutOr;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class UdpSocketTest
{
    /**
     * @param non-empty-string $host
     */
    #[DataSet(['127.0.0.1'])]
    #[DataSet(['[::1]'])]
    public function exchangesWholeDatagrams(string $host): void
    {
        $client = UdpSocket::bind($host, 0);
        $server = UdpSocket::bind($host, 0);

        timeout(sec(2), static function () use ($client, $server) {
            $payload = str_repeat("\0", 65_507);
            $client->send($server->localAddress, '');
            $client->send($server->localAddress, $payload);

            $empty = $server->receive();
            Assert::same($empty->bytes, '');
            Assert::same((string) $empty->sender, (string) $client->localAddress);
            Assert::same($server->receive()->bytes, $payload);
            $server->send($empty->sender, 'ack');
            Assert::same($client->receive()->bytes, 'ack');
        });
    }

    public function configuresNonBlockingIo(): void
    {
        $socket = UdpSocket::bind('127.0.0.1', 0);
        $stream = new \ReflectionProperty(UdpSocket::class, 'stream')->getValue($socket);
        \assert(\is_resource($stream));
        Assert::false(stream_get_meta_data($stream)['blocked']);
        $socket->close();
    }

    public function retainedSmallDatagramsReleaseTheirReceiveBuffers(): void
    {
        $socket = UdpSocket::bind('127.0.0.1', 0);
        $messages = [];
        $start = memory_get_usage();

        for ($i = 0; $i < 100; ++$i) {
            $socket->send($socket->localAddress, 'x');
            $messages[] = $socket->receive();
        }

        Assert::true(memory_get_usage() - $start < 1024 * 1024);
        unset($messages);
    }

    public function reportsARefusedDatagram(): void
    {
        $target = UdpSocket::bind('127.0.0.1', 0);
        $stream = stream_socket_client('udp://' . $target->localAddress);
        \assert($stream !== false);
        $socket = new \ReflectionClass(UdpSocket::class)->newInstanceWithoutConstructor();
        new \ReflectionMethod(UdpSocket::class, '__construct')->invoke($socket, $stream);
        $target->close();
        fwrite($stream, 'query');
        @trigger_error('unrelated', E_USER_WARNING);
        $error = thrown(static fn() => timeout(sec(1), $socket->receive(...)));
        Assert::instanceOf($error, ReadFailed::class);
        Assert::same($error->getMessage(), 'Failed to receive a datagram.');
    }

    public function closeInterruptsAPendingSend(): void
    {
        $socket = UdpSocket::bind('127.0.0.1', 0);
        onTimer(ZERO_DURATION, $socket->close(...));
        Expect::exception(SocketClosed::class);
        $socket->send($socket->localAddress, 'x');
    }

    public function cancelledSendLeavesSocketUsable(): void
    {
        $socket = UdpSocket::bind('127.0.0.1', 0);
        async(static function (Group $group) use ($socket) {
            $send = $group->task(static function () use ($group, $socket) {
                $group->task($group->cancelChildren(...));
                $socket->send($socket->localAddress, 'cancelled');
            });
            Assert::instanceOf(thrown($send->await(...)), TaskCancelled::class);
        });

        $socket->send($socket->localAddress, 'next');
        Assert::same(timeout(sec(1), $socket->receive(...))->bytes, 'next');
    }

    public function cancelledReceiveLeavesSocketUsable(): void
    {
        $socket = UdpSocket::bind('127.0.0.1', 0);
        Assert::same(timeoutOr(ms(10), $socket->receive(...), default: 'cancelled'), 'cancelled');
        $socket->send($socket->localAddress, 'next');
        Assert::same(timeout(sec(1), $socket->receive(...))->bytes, 'next');
    }

    public function closeWakesTheReceiver(): void
    {
        $socket = UdpSocket::bind('127.0.0.1', 0);
        async(static function (Group $group) use ($socket) {
            $pending = $group->task(static fn() => thrown($socket->receive(...)));
            delay(ms(10));
            Assert::instanceOf(thrown($socket->receive(...)), ConcurrentRead::class);
            $socket->close();
            Assert::instanceOf(thrown($socket->receive(...)), SocketClosed::class);
            $socket->close();
            Assert::instanceOf($pending->await(), SocketClosed::class);
        });

        Assert::true($socket->isClosed);
        Assert::instanceOf(thrown(static fn() => $socket->send($socket->localAddress, '')), SocketClosed::class);
    }

    public function oversizedDatagramFailsAsOneMessage(): void
    {
        $socket = UdpSocket::bind('127.0.0.1', 0);
        $error = thrown(static fn() => $socket->send($socket->localAddress, str_repeat('x', 65_508)));
        Assert::instanceOf($error, WriteFailed::class);
        $socket->send($socket->localAddress, 'next');
        Assert::same(timeout(sec(1), $socket->receive(...))->bytes, 'next');
    }
}
