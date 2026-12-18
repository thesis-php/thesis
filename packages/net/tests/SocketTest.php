<?php

declare(strict_types=1);

namespace Thesis\Net;

use Io\Poll\Backend;
use Io\Poll\Context;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Io\ConcurrentRead;
use Thesis\Io\ReadFailed;
use Thesis\Io\UnexpectedEof;
use Thesis\Io\WriteFailed;
use function Thesis\Async\async;
use function Thesis\Async\checkpoint;
use function Thesis\Async\delay;
use function Thesis\Async\onTimer;
use function Thesis\Async\timeout;
use function Thesis\Async\timeoutOr;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final class SocketTest
{
    public function takesOwnershipOfAConnectedTcpStream(): void
    {
        $server = SocketListener::listen('127.0.0.1', 0);
        $stream = stream_socket_client('tcp://' . $server->address, context: stream_context_create());
        \assert($stream !== false);
        $socket = Socket::fromTcpStream($stream);
        $peer = $server->accept();
        \assert($peer !== null);

        try {
            Assert::false(stream_get_meta_data($stream)['blocked']);
            Assert::same((string) $socket->remoteAddress, (string) $server->address);
            $socket->write('x');
            Assert::same($peer->read(1), 'x');
        } finally {
            $socket->close();
            $peer->close();
            $server->close();
        }

        Assert::false(\is_resource($stream));
    }

    public function aPendingReadCallbackPreventsAnotherUntilDelivery(): void
    {
        [$socket, $peer] = Socket::pair();

        try {
            $calls = 0;
            $callback = static function () use (&$calls) {
                ++$calls;
            };
            $cancel = $socket->onReadHangUp($callback);
            Assert::instanceOf(thrown(static fn() => $socket->onReadHangUp($callback)), \LogicException::class);
            $cancel();
            $socket->onReadHangUp($callback);
            $cancel();
            $peer->write('x');
            // The first checkpoint polls the socket, the second runs any callback it queued.
            checkpoint();
            checkpoint();
            Assert::same($calls, new Context()->getBackend() === Backend::Epoll ? 0 : 1);
            Assert::same($socket->tryRead(1), 'x');
            $peer->closeWrite();
            checkpoint();
            checkpoint();
            Assert::same($calls, 1);
            $socket->onReadHangUp($callback);
            $socket->close();
            checkpoint();
            Assert::same($calls, 1);
        } finally {
            $socket->close();
            $peer->close();
        }
    }

    public function closingAfterShutdownSuppressesTheQueuedCallback(): void
    {
        [$socket, $peer] = Socket::pair();

        try {
            $socket->onReadHangUp(static fn() => Assert::fail('Delivered after close.'));
            $peer->closeWrite();
            checkpoint();
            $socket->close();
            checkpoint();
            Assert::true($socket->isClosed);
        } finally {
            $socket->close();
            $peer->close();
        }
    }

    public function closeFinishesWhenReleasingTheReadCallbackThrows(): void
    {
        [$socket, $peer] = Socket::pair();
        $reader = new \Fiber(static fn() => thrown(static fn() => $socket->read(1)));
        $reader->start();
        $failure = new \RuntimeException();
        $socket->onReadHangUp(new readonly class ($failure) {
            public function __construct(
                private \RuntimeException $failure,
            ) {}

            public function __invoke(): void {}

            public function __destruct()
            {
                throw $this->failure;
            }
        });

        Assert::same(thrown($socket->close(...)), $failure);
        checkpoint();
        Assert::true($reader->isTerminated());
        Assert::instanceOf($reader->getReturn(), SocketClosed::class);
        Assert::instanceOf(thrown(static fn() => $peer->tryRead(1)), UnexpectedEof::class);
    }

    public function aHalfCloseWakesBothTheObserverAndTheWaitingTask(): void
    {
        [$left, $right] = Socket::pair();
        $observed = false;
        $left->onReadHangUp(static function () use (&$observed) {
            $observed = true;
        });

        timeout(sec(1), static function (Group $group) use ($left, $right) {
            $wait = $group->task($left->awaitReadHangUp(...));
            checkpoint();
            $right->closeWrite();
            Assert::true($wait->await());
            checkpoint();
        });

        Assert::true($observed);
        Assert::null($left->read(1));
        $left->close();
        $right->close();
    }

    public function fullSocketReportsZeroDespiteAnEarlierWarning(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        \assert(\is_array($pair) && isset($pair[0], $pair[1]));
        stream_set_blocking($pair[0], false);
        $bytes = str_repeat('x', 65_536);

        while (fwrite($pair[0], $bytes) > 0);

        $socket = Socket::fromUnixStream($pair[0]);
        @trigger_error('unrelated', E_USER_WARNING);
        Assert::same($socket->tryWrite('x'), 0);
        Assert::null(timeoutOr(ms(10), static fn() => $socket->writeSome('x')));
        $peer = Socket::fromUnixStream($pair[1]);
        timeout(sec(1), static function (Group $group) use ($socket, $peer) {
            $write = $group->task(static fn() => $socket->write('!'));
            checkpoint();
            Assert::false($write->isDone);
            do {
                $bytes = $peer->read(65_536);
                Assert::notNull($bytes);
            } while (!str_ends_with($bytes, '!'));
            $write->await();
        });
        $socket->close();
        $peer->close();
    }

    public function triesAReadWithoutWaitingForData(): void
    {
        [$left, $right] = Socket::pair();

        Assert::null($right->tryRead(1));
        $left->write('xy');
        Assert::same($right->tryRead(1), 'x');
        Assert::same($right->read(1), 'y');
        $left->close();

        Assert::instanceOf(thrown(static fn() => $right->tryRead(1)), UnexpectedEof::class);
        $right->close();
    }

    public function immediateWritesStopAtThePacingLimitUntilTheNextTick(): void
    {
        [$socket, $peer] = Socket::pair();

        for ($i = 0; $i < 16; ++$i) {
            Assert::same($socket->tryWrite('x'), 1);
        }

        Assert::same($socket->tryWrite('y'), 0);
        checkpoint();
        Assert::same($socket->tryWrite('z'), 1);
        Assert::same(readExactly($peer, 17), str_repeat('x', 16) . 'z');
    }

    public function writeSomeReturnsThePrefixAcceptedByThePlaintextSocket(): void
    {
        [$socket, $peer] = Socket::pair();
        $bytes = str_repeat('ab', 4 * 1024 * 1024);
        $written = timeout(sec(1), static fn() => $socket->writeSome($bytes));
        Assert::true($written < \strlen($bytes));
        Assert::true(readExactly($peer, $written) === substr($bytes, 0, $written));
    }

    public function readsWhatThePeerWrites(): void
    {
        [$left, $right] = Socket::pair();

        $left->write('hello');

        Assert::same($right->read(100), 'hello');
    }

    public function readsMoreThanThePhpChunkAtOnce(): void
    {
        [$client, $server] = tcpPair();
        $client->write(str_repeat('x', 100_000));
        delay(ms(10));

        Assert::true(\strlen($server->read(65_536) ?? '') > 8192);
    }

    public function transfersLargePayloadsBothWaysAtOnce(): void
    {
        [$client, $server] = tcpPair();
        $up = random_bytes(8_000_000);
        $down = random_bytes(8_000_000);

        [$receivedUp, $receivedDown] = exchange($client, $server, $up, $down);

        Assert::true($receivedUp === $up);
        Assert::true($receivedDown === $down);
    }

    #[DataSet([false], 'another write')]
    #[DataSet([true], 'half-close')]
    public function aPacedWriteKeepsItsPlace(bool $halfClose): void
    {
        [$left, $right] = Socket::pair();
        timeout(sec(1), static function () use ($left, $right, $halfClose) {
            async(static function (Group $group) use ($left, $halfClose) {
                $group->task(static function () use ($left, $halfClose) {
                    checkpoint();

                    if ($halfClose) {
                        $left->closeWrite();
                    } else {
                        $left->write('B');
                    }
                });
                $group->task(static function () use ($left) {
                    for ($i = 0; $i < 16; ++$i) {
                        $left->write('.');
                    }

                    $left->write('A');
                });
            });

            $expected = str_repeat('.', 16) . ($halfClose ? 'A' : 'AB');
            Assert::same(readExactly($right, \strlen($expected)), $expected);
        });
    }

    public function writesOfConcurrentFibersDoNotInterleave(): void
    {
        [$left, $right] = Socket::pair();
        $a = str_repeat('a', 2_000_000);
        $b = str_repeat('b', 2_000_000);

        $received = timeout(sec(2), static function (Group $group) use ($left, $right, $a, $b) {
            $group->task(static fn() => $left->write($a));
            $group->task(static fn() => $left->write($b));
            $group->task(static fn() => $left->write('c'));

            return readExactly($right, 4_000_001);
        });

        Assert::true($received === $a . $b . 'c');
        Assert::same($left->tryWrite('d'), 1);
    }

    public function readsThatNeverWaitStillLetOtherCallbacksRun(): void
    {
        [$left, $right] = Socket::pair();
        $left->write(str_repeat('x', 1000));
        $progress = new class {
            public int $reads = 0;

            public ?int $readsWhenTicked = null;
        };
        // A callback of the loop: it runs if the loop has ticked.
        onTimer(ZERO_DURATION, static function () use ($progress) {
            $progress->readsWhenTicked = $progress->reads;
        });

        for (; $progress->reads < 1000; ++$progress->reads) {
            $right->read(1);
        }

        Assert::true(\is_int($progress->readsWhenTicked) && $progress->readsWhenTicked < 1000);
    }

    public function returnsNullOnceThePeerHasClosedAndEverythingIsRead(): void
    {
        @trigger_error('unrelated', E_USER_WARNING);
        [$left, $right] = Socket::pair();
        Assert::null(error_get_last());
        $left->write('last');
        $left->close();

        Assert::same($right->read(100), 'last');
        Assert::null($right->read(100));
    }

    public function throwsReadFailedOnReset(): void
    {
        [$client, $accepted] = tcpPair();
        $client->abort();
        $client->abort();
        Assert::true($client->isClosed);
        delay(ms(10));
        Expect::exception(ReadFailed::class)->withMessage('The connection is broken: reset by the peer or timed out.');
        @trigger_error('unrelated', E_USER_WARNING);

        $accepted->read(100);
    }

    public function abortClosesAUnixSocketNormally(): void
    {
        [$writer, $reader] = Socket::pair();
        $writer->write('last');
        $writer->abort();

        Assert::true($writer->isClosed);
        Assert::same($reader->read(4), 'last');
        Assert::null($reader->read(1));
    }

    public function throwsSocketClosedAfterClose(): void
    {
        [$left] = Socket::pair();
        $left->close();
        $left->close();

        Assert::true($left->isClosed);
        Expect::exception(SocketClosed::class)->withMessage('The socket is closed.');

        $left->read(1);
    }

    public function rejectsEveryOperationAfterClose(): void
    {
        [$left] = Socket::pair();
        $left->close();

        $left->write('');
        Assert::same($left->tryWrite(''), 0);
        Assert::instanceOf(thrown(static fn() => $left->onReadHangUp(static fn() => null)), SocketClosed::class);
        $failures = [
            thrown(static fn() => $left->tryWrite('x')),
            thrown(static fn() => $left->write('x')),
            thrown($left->closeWrite(...)),
            thrown(static fn() => timeout(ms(100), $left->closeWrite(...))),
            thrown(static fn() => $left->enableTls(new ClientTls(peerName: 'server.test'))),
        ];

        foreach ($failures as $failure) {
            Assert::instanceOf($failure, SocketClosed::class);
            Assert::same($failure->getMessage(), 'The socket is closed.');
        }
    }

    public function closeEndsEveryWaitingWrite(): void
    {
        [$left, $right] = Socket::pair();

        $bytes = str_repeat('a', 10_000_000);

        [$first, $second] = async(static function (Group $group) use ($left, $bytes) {
            $first = $group->task(static fn() => thrown(static fn() => $left->write($bytes)));
            // waits for the write above
            $second = $group->task(static fn() => thrown(static fn() => $left->write('b')));
            delay(ms(10));
            $left->close();

            return [$first->await(), $second->await()];
        });

        Assert::instanceOf($first, SocketClosed::class);
        Assert::instanceOf($second, SocketClosed::class);
        Assert::same($second->getMessage(), 'The socket was closed while writing.');
        Assert::false($right->isClosed);
    }

    public function closeEndsAWaitingRead(): void
    {
        [$left, $right] = Socket::pair();
        Expect::exception(SocketClosed::class)->withMessage('The socket was closed while reading.');

        async(static function (Group $group) use ($left) {
            $group->task(static fn() => $left->read(1));
            delay(ms(10));
            $left->close();
        });
        unset($right);
    }

    public function rejectsASecondReader(): void
    {
        [$left, $right] = Socket::pair();
        Expect::exception(ConcurrentRead::class)->withMessage('A read is already in progress.');

        async(static function (Group $group) use ($left) {
            $group->daemon(static fn() => $left->read(1));
            delay(ms(10));
            Assert::instanceOf(thrown(static fn() => $left->tryRead(1)), ConcurrentRead::class);
            $left->read(1);
        });
        unset($right);
    }

    public function cancelledReadTakesNothing(): void
    {
        [$left, $right] = Socket::pair();

        $cancelled = timeoutOr(ms(10), static fn() => $right->read(1), default: 'cancelled');
        $left->write('x');

        Assert::same($cancelled, 'cancelled');
        Assert::same($right->read(1), 'x');
    }

    public function secondReaderIsAnErrorEvenIfBytesHaveArrivedForTheFirst(): void
    {
        [$left, $right] = Socket::pair();
        Expect::exception(ConcurrentRead::class)->withMessage('A read is already in progress.');

        // without the error, the first reader would wait forever for the bytes the second has taken
        timeout(sec(1), static fn() => async(static function (Group $group) use ($left, $right) {
            $group->task(static fn() => $right->read(100));
            delay(ms(1));
            $left->write('for the first');
            $right->read(100);
        }));
    }

    public function writesThatNeverWaitStillLetOtherCallbacksRun(): void
    {
        [$left, $right] = Socket::pair();
        $progress = new class {
            public int $writes = 0;

            public ?int $writesWhenTicked = null;
        };
        // A callback of the loop: it runs if the loop has ticked.
        onTimer(ZERO_DURATION, static function () use ($progress) {
            $progress->writesWhenTicked = $progress->writes;
        });

        // few enough to fit into the buffer of the socket: each small write costs it far more than a byte
        for (; $progress->writes < 100; ++$progress->writes) {
            $left->write('x');
        }

        Assert::true(\is_int($progress->writesWhenTicked) && $progress->writesWhenTicked < 100);
        unset($right);
    }

    public function readDoesNotAllocateTheWholeMaxUpFront(): void
    {
        [$left, $right] = Socket::pair();
        $left->write('x');
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        $right->read(512 * 1_048_576);

        Assert::true(memory_get_peak_usage() - $before < 4 * 1_048_576);
    }

    public function writeDoesNotSlipIntoRoomFreedForAWaitingWrite(): void
    {
        [$left, $right] = Socket::pair();
        $a = str_repeat('a', 4_000_000);

        $received = async(static function (Group $group) use ($left, $right, $a) {
            $group->task(static fn() => $left->write($a));
            delay(ms(1));
            // frees room while the first write still waits, then a second write starts before it resumes
            $received = readExactly($right, 1000);
            Assert::same($left->tryWrite('x'), 0);
            $group->task(static fn() => $left->write('bcde'));
            delay(ms(1));

            return $received . readExactly($right, 4_000_004 - 1000);
        });

        Assert::true($received === $a . 'bcde');
    }

    public function writeCancelledAfterSendingAPartClosesTheSocket(): void
    {
        [$left, $right] = Socket::pair();

        timeoutOr(ms(10), static fn() => $left->write(str_repeat('x', 10_000_000)));

        Assert::true($left->isClosed);
        Assert::false($right->isClosed);
    }

    public function writeCancelledBeforeSendingLeavesTheSocketOpen(): void
    {
        [$left, $right] = Socket::pair();

        async(static function (Group $group) use ($left, $right) {
            $group->task(static fn() => $left->write(str_repeat('a', 10_000_000)));
            delay(ms(10));

            // waits for the write above
            timeoutOr(ms(10), static fn() => $left->write('b'));

            Assert::false($left->isClosed);
            readExactly($right, 10_000_000);
        });

        $left->write('c');
        Assert::same($right->read(1), 'c');
    }

    public function throwsWriteFailedOnceThePeerIsGone(): void
    {
        [$left, $right] = Socket::pair();
        $right->close();
        $failure = thrown(static fn() => $left->write('x'));

        Assert::instanceOf($failure, WriteFailed::class);
        Assert::string($failure->getMessage())->contains('Broken pipe');
        Assert::false($left->isClosed);
    }

    public function closeWriteWaitsForTheWriteInProgress(): void
    {
        [$left, $right] = Socket::pair();
        $bytes = str_repeat('a', 4_000_000);

        $received = async(static function (Group $group) use ($left, $right, $bytes) {
            $group->task(static fn() => $left->write($bytes));
            delay(ms(1));
            $group->task($left->closeWrite(...));

            return readExactly($right, 4_000_000);
        });

        Assert::true($received === $bytes);
        Assert::null($right->read(1));
    }

    public function closeWriteSendsTheEndAndKeepsReading(): void
    {
        [$client, $server] = tcpPair();
        $client->write('request');
        $client->closeWrite();

        Assert::same(readExactly($server, 7), 'request');

        Assert::null($server->read(1));
        Assert::instanceOf(thrown(static fn() => $client->tryWrite('late')), WriteFailed::class);
        $server->write('response');
        Assert::same(readExactly($client, 8), 'response');
    }

    public function knowsItsAddresses(): void
    {
        [$client, $server] = tcpPair();

        Assert::instanceOf($client->remoteAddress, InetAddress::class);
        Assert::same((string) $client->remoteAddress, (string) $server->localAddress);
        Assert::same((string) $client->localAddress, (string) $server->remoteAddress);
        Assert::same((string) Socket::pair()[0]->remoteAddress, 'unix:');
    }

    public function knowsIpv6Addresses(): void
    {
        [$client] = tcpPair('::1');

        Assert::string((string) $client->remoteAddress)->startsWith('[::1]:');
    }
}
