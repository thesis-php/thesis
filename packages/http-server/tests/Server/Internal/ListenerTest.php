<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;
use Thesis\Async\Deferred;
use Thesis\Async\Event\TaskCreated;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Dispatcher;
use Thesis\Http\ContentCoding\Internal\Codings;
use Thesis\Http\Server;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Context;
use Thesis\Http\Server\ErrorHandler\HtmlErrorHandler;
use Thesis\Http\Server\Event;
use Thesis\Http\Server\RequestIdGenerator\FromHeader;
use Thesis\Http\Server\Response;
use Thesis\Io\Buffer;
use Thesis\Net\Certificate;
use Thesis\Net\InetAddress;
use Thesis\Net\Server as SocketListener;
use Thesis\Net\ServerTls;
use Thesis\Net\Socket;
use Thesis\Net\TlsFailed;
use Thesis\TestoPlugin\VirtualTime;
use Thesis\Time\WallClock;
use function Thesis\Async\async;
use function Thesis\Async\checkpoint;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Async\observe;
use function Thesis\Async\shield;
use function Thesis\Async\throwIfCancelled;
use function Thesis\Async\timeout;
use function Thesis\Async\timeoutOr;
use function Thesis\Http\thrown;
use function Thesis\Time\sec;

/**
 * @phpstan-import-type ClosureHandler from Server
 */
#[Test]
#[Covers(Listener::class)]
final class ListenerTest
{
    #[VirtualTime]
    public function activeConnectionsShareTheOriginalShutdownDeadline(): void
    {
        timeout(sec(10), static fn() => async(static function (Group $group) {
            $socketListener = SocketListener::listen('127.0.0.1', 0);
            $address = $socketListener->address;
            \assert($address instanceof InetAddress);
            /** @var Deferred<null> */
            $entered = new Deferred();
            $failures = 0;
            $onFailure = static function (Event\ConnectionHandlingFailed $event) use (&$failures) {
                ++$failures;
            };
            $listener = self::listener(
                socketListener: $socketListener,
                handler: static function () use ($entered) {
                    $entered->complete(null);
                    delay(sec(20));

                    return new Response();
                },
                config: new Config(0, shutdownTimeout: sec(3)),
                dispatcher: new Dispatcher([$onFailure]),
            );
            $serving = $group->task($listener->run(...));
            $client = Socket::connect('127.0.0.1', $address->port);

            try {
                $client->write("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
                $entered->await();
                $start = now();

                $listener->stop($start->sub(sec(2)));
                $serving->await();

                Assert::equals(now()->sub($start), sec(1));
                Assert::null($client->read(1));
                Assert::same($failures, 0);
            } finally {
                $client->close();
                $listener->stop();
            }
        }));
    }

    #[VirtualTime]
    public function closesTheSocketWhenRunIsCalledFromACancelledTask(): void
    {
        async(static function (Group $group) {
            $socket = SocketListener::listen('127.0.0.1', 0);
            $listener = self::listener($socket, static fn() => new Response());
            $task = $group->task(static function () use ($listener) {
                try {
                    delay(sec(20));
                } finally {
                    $listener->run();
                }
            });
            delay(sec(1));

            $task->cancel();

            Assert::instanceOf(thrown($task->await(...)), TaskCancelled::class);
            Assert::true($socket->isClosed);
        });
    }

    public function closesTheSocketBeforeNotifyingThatACancelledListenerIsStopping(): void
    {
        async(static function (Group $group) {
            $socket = SocketListener::listen('127.0.0.1', 0);
            /** @var Deferred<null> */
            $started = new Deferred();
            $wasClosedOnStop = null;
            $onStart = static function (Event\ServerStarted $event) use ($started) {
                $started->complete(null);
            };
            $onStop = static function (Event\ServerStopping $event) use ($socket, &$wasClosedOnStop) {
                $wasClosedOnStop = $socket->isClosed;
            };
            $listener = self::listener(
                socketListener: $socket,
                handler: static fn() => new Response(),
                dispatcher: new Dispatcher([$onStart, $onStop]),
            );
            $serving = $group->task($listener->run(...));
            $started->await();

            $serving->cancel();

            Assert::instanceOf(thrown($serving->await(...)), TaskCancelled::class);
            Assert::true($wasClosedOnStop);
        });
    }

    #[VirtualTime]
    public function aStartupObserverFailureClosesTransportsBeforeWaitingForConnectionCleanup(): void
    {
        timeout(sec(10), static fn() => async(static function (Group $group) {
            $socket = SocketListener::listen('127.0.0.1', 0);
            $address = $socket->address;
            \assert($address instanceof InetAddress);
            /** @var Deferred<null> */
            $entered = new Deferred();
            /** @var Deferred<null> */
            $fail = new Deferred();
            /** @var Deferred<null> */
            $cleaning = new Deferred();
            /** @var Deferred<null> */
            $release = new Deferred();
            $expected = new \RuntimeException('Startup observer failed.');
            $stopped = 0;
            $onStart = static function (Event\ServerStarted $event) use ($fail, $expected) {
                $fail->await();

                throw $expected;
            };
            $onStopped = static function (Event\ServerStopped $event) use (&$stopped) {
                ++$stopped;
            };
            $listener = self::listener(
                socketListener: $socket,
                handler: static function () use ($entered, $cleaning, $release) {
                    $entered->complete(null);

                    try {
                        delay(sec(20));
                    } finally {
                        shield(static function () use ($cleaning, $release) {
                            $cleaning->complete(null);
                            $release->await();
                        });
                    }

                    return new Response();
                },
                dispatcher: new Dispatcher([$onStart, $onStopped]),
            );
            $serving = $group->task(static fn() => thrown($listener->run(...)));
            $client = Socket::connect('127.0.0.1', $address->port);

            try {
                $client->write("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
                $entered->await();
                $fail->complete(null);
                $cleaning->await();
                Assert::true($socket->isClosed);
                Assert::null(timeoutOr(sec(1), static fn() => $client->read(1), 'The connection stayed open.'));
                Assert::false($serving->isDone);
            } finally {
                $release->complete(null);
                $client->close();
            }

            Assert::same($serving->await(), $expected);
            Assert::same($stopped, 1);
        }));
    }

    public function reportsAnActiveHandlerFailureAfterShutdownStarts(): void
    {
        timeout(sec(10), static fn() => async(static function (Group $group) {
            $socket = SocketListener::listen('127.0.0.1', 0);
            $address = $socket->address;
            \assert($address instanceof InetAddress);
            /** @var Deferred<null> */
            $entered = new Deferred();
            /** @var Deferred<null> */
            $stopping = new Deferred();
            /** @var Deferred<\Throwable> */
            $failure = new Deferred();
            $expected = new \RuntimeException('Handler failed during shutdown.');
            $onStopping = static function (Event\ServerStopping $event) use ($stopping) {
                $stopping->complete(null);
            };
            $onFailure = static function (Event\ConnectionHandlingFailed $event) use ($failure) {
                $failure->complete($event->error);
            };
            $listener = self::listener(
                socketListener: $socket,
                handler: static function () use ($entered, $stopping, $expected) {
                    $entered->complete(null);
                    $stopping->await();

                    throw $expected;
                },
                dispatcher: new Dispatcher([$onStopping, $onFailure]),
            );
            $serving = $group->task($listener->run(...));
            $client = Socket::connect('127.0.0.1', $address->port);

            try {
                $client->write("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
                $entered->await();
                $listener->stop();
                $serving->await();

                Assert::same($failure->await(), $expected);
            } finally {
                $client->close();
                $listener->stop();
            }
        }));
    }

    public function skipsReportingAHandshakeInterruptedByShutdown(): void
    {
        timeout(sec(1), static fn() => async(static function (Group $group) {
            $socket = SocketListener::listen('127.0.0.1', 0);
            $address = $socket->address;
            \assert($address instanceof InetAddress);
            /** @var Deferred<null> */
            $accepted = new Deferred();
            $failures = 0;
            $onAccepted = static function (Event\ConnectionAccepted $event) use ($accepted) {
                $accepted->complete(null);
            };
            $onFailure = static function (Event\TlsHandshakeFailed $event) use (&$failures) {
                ++$failures;
            };
            $listener = self::listener(
                socketListener: $socket,
                handler: static fn() => throw new \LogicException('Unexpected HTTP request.'),
                dispatcher: new Dispatcher([$onAccepted, $onFailure]),
                tls: new ServerTls(new Certificate(__DIR__)),
            );
            $serving = $group->task($listener->run(...));
            $client = Socket::connect('127.0.0.1', $address->port);

            try {
                $accepted->await();
                $listener->stop();
                $serving->await();

                Assert::null($client->read(1));
                Assert::same($failures, 0);
            } finally {
                $client->close();
                $listener->stop();
            }
        }));
    }

    public function reportsAHandshakeErrorAfterTheListenerCloses(): void
    {
        timeout(sec(1), static fn() => async(static function (Group $group) {
            $socket = SocketListener::listen('127.0.0.1', 0);
            $address = $socket->address;
            \assert($address instanceof InetAddress);
            /** @var Deferred<\Throwable> */
            $failure = new Deferred();
            $onAccepted = static function (Event\ConnectionAccepted $event) use ($socket, $group) {
                $group->task(static function () use ($socket) {
                    checkpoint();
                    $socket->close();
                });
            };
            $onFailure = static function (Event\TlsHandshakeFailed $event) use ($failure) {
                $failure->complete($event->error);
            };
            $listener = self::listener(
                socketListener: $socket,
                handler: static fn() => throw new \LogicException('Unexpected HTTP request.'),
                dispatcher: new Dispatcher([$onAccepted, $onFailure]),
                tls: new ServerTls(new Certificate(__DIR__)),
            );
            $client = Socket::connect('127.0.0.1', $address->port);
            $client->write("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
            $serving = $group->task($listener->run(...));

            try {
                $serving->await();

                Assert::instanceOf($failure->await(), TlsFailed::class);
            } finally {
                $client->close();
                $listener->stop();
            }
        }));
    }

    public function doesNotLogCancellationDuringTheClosedConnectionEvent(): void
    {
        $file = @tempnam(sys_get_temp_dir(), 'thesis-http-');
        \assert($file !== false);
        $previous = \ini_get('error_log');
        \assert($previous !== false);
        ini_set('error_log', $file);

        try {
            timeout(sec(2), static fn() => async(static function (Group $group) {
                $socket = SocketListener::listen('127.0.0.1', 0);
                $address = $socket->address;
                \assert($address instanceof InetAddress);
                /** @var Deferred<null> */
                $entered = new Deferred();
                $closed = 0;
                $onClosed = static function (Event\ConnectionClosed $event) use (&$closed) {
                    ++$closed;
                    throwIfCancelled();
                };
                $listener = self::listener(
                    socketListener: $socket,
                    handler: static function () use ($entered) {
                        $entered->complete(null);
                        delay(sec(20));

                        return new Response();
                    },
                    config: new Config(0, shutdownTimeout: sec(0)),
                    dispatcher: new Dispatcher([$onClosed]),
                );
                $serving = $group->task($listener->run(...));
                $client = Socket::connect('127.0.0.1', $address->port);

                try {
                    $client->write("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
                    $entered->await();
                    $listener->stop();
                    $serving->await();

                    Assert::same($closed, 1);
                } finally {
                    $client->close();
                    $listener->stop();
                }
            }));

            Assert::same(@file_get_contents($file), '');
        } finally {
            ini_set('error_log', $previous);
            @unlink($file);
        }
    }

    public function idleTimeoutOfZeroExpiresWithoutAQueuedTimer(): void
    {
        $queuedTimers = 0;
        $onTask = static function (TaskCreated $event) use (&$queuedTimers) {
            if ($event->label === 'HTTP socket deadlines') {
                ++$queuedTimers;
            }
        };
        $run = static fn() => timeout(sec(2), static fn() => async(static function (Group $group) {
            $socket = SocketListener::listen('127.0.0.1', 0);
            $address = $socket->address;
            \assert($address instanceof InetAddress);
            $listener = self::listener(
                socketListener: $socket,
                handler: static fn() => new Response(),
                config: new Config(0, idleTimeout: sec(0), writeTimeout: sec(0)),
            );
            $serving = $group->task($listener->run(...));
            $client = Socket::connect('127.0.0.1', $address->port);

            try {
                $client->write("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
                $buffer = new Buffer();
                $buffer->fillUntil($client, "\r\n\r\n");
                Assert::string($buffer->readUntil("\r\n\r\n"))->startsWith("HTTP/1.1 200 OK\r\n");
                Assert::null($client->read(1));
            } finally {
                $client->close();
                $listener->stop();
                $serving->await();
            }
        }));
        observe(new Dispatcher([$onTask]), $run);

        Assert::same($queuedTimers, 0);
    }

    /**
     * @param ClosureHandler $handler
     */
    private static function listener(
        SocketListener $socketListener,
        \Closure $handler,
        Config $config = new Config(0),
        Dispatcher $dispatcher = new Dispatcher(),
        ?ServerTls $tls = null,
    ): Listener {
        return new Listener(
            socketListener: $socketListener,
            handler: $handler,
            config: $config,
            decoders: new Codings([]),
            tls: $tls,
            maxConnections: 1,
            context: new Context(new HtmlErrorHandler(), $dispatcher),
            clock: new WallClock(),
            requestIdGenerator: new FromHeader(),
        );
    }
}
