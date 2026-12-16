<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Psr\Clock\ClockInterface;
use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Dispatcher;
use Thesis\Http\Body\Chunks;
use Thesis\Http\Body\InMemory;
use Thesis\Http\ContentCoding\Gzip;
use Thesis\Http\Headers;
use Thesis\Http\Method;
use Thesis\Http\Server\Event\RequestEnded;
use Thesis\Http\Server\Event\RequestStarted;
use Thesis\Http\Server\Internal\Connection;
use Thesis\Http\Server\Stub\PrefixedBodyReader;
use Thesis\Http\Server\Stub\RecordingWriter;
use Thesis\Http\Server\Stub\StubBodyReader;
use Thesis\Http\Server\Stub\TimedReader;
use Thesis\Io\Buffer;
use Thesis\Io\Reader;
use Thesis\Io\ReadFailed;
use Thesis\Io\StreamClosed;
use Thesis\Io\StringReader;
use Thesis\Io\Writer;
use Thesis\Net\Socket;
use Thesis\TestoPlugin\VirtualTime;
use function Thesis\Async\async;
use function Thesis\Async\checkpoint;
use function Thesis\Async\delay;
use function Thesis\Async\timeout;
use function Thesis\Http\serverContext;
use function Thesis\Http\thrown;
use function Thesis\Http\withoutResponseDate;
use function Thesis\Time\sec;

#[Test]
final class ConnectionTest
{
    public function closingAConnectionReleasesBothStreamsAndPreventsAnotherRead(): void
    {
        [$input, $output] = Socket::pair();
        $connection = new Connection($input, $output, new Config('/test.sock'));
        Assert::true($connection->canAcceptNextRequest);
        $connection->close();
        Assert::true($input->isClosed);
        Assert::true($output->isClosed);
        Assert::false($connection->canAcceptNextRequest);
        $connection->run(serverContext(), static fn() => throw new \LogicException('Closed connection reached handler.'));
    }

    public function stoppingWhileReadingABufferedHeadPreventsTheNextDispatch(): void
    {
        $first = "GET /first HTTP/1.1\r\nHost: local\r\n\r\n";
        $second = "GET /second HTTP/1.1\r\nHost: local\r\n\r\n";
        $output = new RecordingWriter();
        /** @var Deferred<null> */
        $finished = new Deferred();
        $onEnd = static function (RequestEnded $event) use ($finished) {
            if ($event->request->uri->getRawPath() === '/first') {
                $finished->complete(null);
            }
        };
        $connection = new Connection(
            input: new StringReader($first . $second),
            output: $output,
            config: new Config('/test.sock'),
            requestEnded: new Dispatcher([$onEnd]),
        );
        $paths = [];

        async(static function (Group $group) use ($connection, $finished, &$paths) {
            $group->task(static function () use ($connection, $finished) {
                $finished->await();
                $connection->stop();
            });
            $connection->run(serverContext(), static function (Request $request) use (&$paths) {
                $paths[] = $request->uri->getRawPath();

                return new Response();
            });
        });

        Assert::same($paths, ['/first']);
        Assert::false($connection->canAcceptNextRequest);
    }

    public function stopsAnIdleConnectionAfterAHandlerFails(): void
    {
        [$socket, $peer] = Socket::pair();
        $connection = new Connection($socket, new RecordingWriter(), new Config(0));
        $peer->write("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
        $expected = new \RuntimeException('Handler failed.');

        $error = thrown(static fn() => $connection->run(serverContext(), static fn() => throw $expected));
        $connection->stop();

        Assert::same($error, $expected);
        Assert::true($socket->isClosed);
    }

    public function aStandaloneConnectionLeavesTheReadCallbackToItsCaller(): void
    {
        [$socket, $peer] = Socket::pair();
        $output = new RecordingWriter();
        $connection = new Connection($socket, $output, new Config(0));
        $peer->write("GET / HTTP/1.1\r\nHost: local\r\nConnection: close\r\n\r\n");

        try {
            $connection->run(serverContext(), static function () use ($socket) {
                $socket->onReadHangUp(static fn() => null);

                return new Response(body: 'handled');
            });

            Assert::string($output->bytes)->endsWith("\r\n\r\nhandled");
        } finally {
            $connection->close();
        }
    }

    public function probesForBufferedInputWithoutWaitingForPeerShutdown(): void
    {
        async(static function (Group $group) {
            [$socket, $peer] = Socket::pair();
            $output = new RecordingWriter();
            $connection = new Connection($socket, $output, new Config(0));
            $peer->write("GET / HTTP/1.1\r\nHost: local\r\nConnection: close\r\n\r\n");
            $handler = static function () use ($peer, $socket) {
                // The head reader has finished. Only the queued probe can take this byte.
                $peer->write('G');
                checkpoint();
                Assert::null($socket->tryRead(1));

                return new Response(body: 'handled');
            };
            $serving = $group->task(static fn() => $connection->run(serverContext(), $handler));
            $connection->task = $serving;

            try {
                $serving->await();
                Assert::string($output->bytes)->endsWith("\r\n\r\nhandled");
            } finally {
                $connection->close();
            }
        });
    }

    public function closingBeforeTheQueuedProbeRunsReleasesTheConnection(): void
    {
        async(static function (Group $group) {
            $serving = $group->task(static function () use (&$serving) {
                [$socket, $peer] = Socket::pair();
                $peer->write("GET / HTTP/1.1\r\nHost: local\r\nConnection: close\r\n\r\n");
                $connection = new Connection($socket, new RecordingWriter(), new Config(0));
                $connection->task = $serving;
                $reference = \WeakReference::create($connection);

                try {
                    $connection->run(serverContext(), static fn() => new Response());
                } finally {
                    $connection->close();
                }

                unset($connection);
                Assert::null($reference->get());
            });
        });
    }

    public function ignoresALocalCloseDuringADisconnectProbe(): void
    {
        async(static function (Group $group) {
            [$socket, $peer] = Socket::pair();
            $output = new RecordingWriter();
            $connection = new Connection($socket, $output, new Config(0));
            $peer->write("GET / HTTP/1.1\r\nHost: local\r\nConnection: close\r\n\r\n");
            $serving = $group->task(static fn() => $connection->run(serverContext(), static function () use ($socket) {
                $socket->close();
                checkpoint();

                return new Response(body: 'handled');
            }));
            $connection->task = $serving;

            $serving->await();

            Assert::string($output->bytes)->endsWith("\r\n\r\nhandled");
            $connection->close();
        });
    }

    #[VirtualTime]
    public function leavesAnInProgressReadWithTheRequestBody(): void
    {
        timeout(sec(5), static fn() => async(static function (Group $group) {
            [$socket, $peer] = Socket::pair();
            $output = new RecordingWriter();
            $connection = new Connection($socket, $output, new Config(0));
            /** @var Deferred<null> */
            $entered = new Deferred();
            $handler = static function (Request $request) use ($entered) {
                $entered->complete(null);

                return new Response(body: $request->body->readBytes());
            };
            $serving = $group->task(static fn() => $connection->run(serverContext(), $handler));
            $connection->task = $serving;
            $peer->write("POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 2\r\nConnection: close\r\n\r\n");
            $entered->await();
            $peer->write('ab');
            $serving->await();

            Assert::string($output->bytes)->endsWith("\r\n\r\nab");
            $connection->close();
        }));
    }

    #[VirtualTime]
    public function preservesAPipelinedHeadFoundByTheDisconnectProbe(): void
    {
        timeout(sec(5), static fn() => async(static function (Group $group) {
            [$socket, $peer] = Socket::pair();
            $output = new RecordingWriter();
            /** @var Deferred<null> */
            $entered = new Deferred();
            $onStart = static function (RequestStarted $event) use ($peer) {
                if ($event->request->uri->getRawPath() === '/first') {
                    $wire = "GET /second HTTP/1.1\r\nHost: local\r\n\r\n";
                    Assert::same($peer->tryWrite($wire), \strlen($wire));
                }
            };
            $connection = new Connection(
                input: $socket,
                output: $output,
                config: new Config(0),
                requestStarted: new Dispatcher([$onStart]),
            );
            $handler = static function (Request $request) use ($entered) {
                checkpoint();

                if ($request->uri->getRawPath() === '/second') {
                    Assert::same($request->method, 'GET');
                    $entered->complete(null);
                    delay(sec(20));
                }

                return new Response(body: $request->uri->getRawPath());
            };
            $serving = $group->task(static fn() => $connection->run(serverContext(), $handler));
            $connection->task = $serving;
            $peer->write("GET /first HTTP/1.1\r\nHost: local\r\n\r\n");

            $entered->await();
            $peer->closeWrite();

            Assert::instanceOf(thrown($serving->await(...)), TaskCancelled::class);
            Assert::string($output->bytes)->endsWith("\r\n\r\n/first");
            $connection->close();
        }));
    }

    #[VirtualTime]
    public function keepsReadingBufferedRequestsAfterThePeerClosesItsWriteSide(): void
    {
        async(static function (Group $group) {
            [$socket, $peer] = Socket::pair();
            $output = new RecordingWriter();
            $connection = new Connection($socket, $output, new Config(0));
            $peer->write("GET /first HTTP/1.1\r\nHost: local\r\n\r\n"
                . "GET /second HTTP/1.1\r\nHost: local\r\nConnection: close\r\n\r\n");
            $peer->closeWrite();
            $paths = [];
            $serving = $group->task(static function () use ($connection, &$paths) {
                $connection->run(serverContext(), static function (Request $request) use (&$paths) {
                    if ($request->uri->getRawPath() === '/first') {
                        checkpoint();
                    }
                    $paths[] = $request->uri->getRawPath();

                    return new Response();
                });
            });
            $connection->task = $serving;

            Assert::instanceOf(thrown($serving->await(...)), TaskCancelled::class);
            Assert::same($paths, ['/first', '/second']);
            $connection->close();
        });
    }

    #[VirtualTime]
    public function keepsWatchingTheSameSocketAcrossKeepAliveRequests(): void
    {
        timeout(sec(5), static fn() => async(static function (Group $group) {
            [$socket, $peer] = Socket::pair();
            $connection = new Connection($socket, $socket, new Config(0));
            $handler = static function (Request $request) {
                checkpoint();

                return new Response(body: $request->uri->getRawPath());
            };
            $serving = $group->task(static fn() => $connection->run(serverContext(), $handler));
            $connection->task = $serving;

            try {
                $wire = new Buffer();
                $peer->write("GET /first HTTP/1.1\r\nHost: local\r\n\r\n");
                $wire->fillUntil($peer, "\r\n\r\n");
                $wire->readUntil("\r\n\r\n");
                $wire->fill($peer, 6);
                Assert::same($wire->read(6), '/first');

                $peer->write("GET /second HTTP/1.1\r\nHost: local\r\nConnection: close\r\n\r\n");
                $wire->fillUntil($peer, "\r\n\r\n");
                $wire->readUntil("\r\n\r\n");
                $wire->fill($peer, 7);
                Assert::same($wire->read(7), '/second');
                $serving->await();
            } finally {
                $connection->close();
                $peer->close();
            }
        }));
    }

    public function echoesTwoRequests(): void
    {
        $wire = "POST /first HTTP/1.1\r\nHost: local\r\nTransfer-Encoding: chunked\r\n\r\n"
            . "1\r\na\r\n1\r\nb\r\n0\r\nX-End: yes\r\n\r\n"
            . "POST /second HTTP/1.1\r\nHost: local\r\nContent-Length: 3\r\nConnection: close\r\n\r\nxyz";
        $expected = "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n1\r\na\r\n1\r\nb\r\n0\r\nX-End: yes\r\n\r\n"
            . "HTTP/1.1 200 OK\r\nContent-Length: 3\r\nConnection: close\r\n\r\nxyz";
        $config = new Config('/test.sock');

        for ($split = 0; $split <= \strlen($wire); ++$split) {
            $input = new class ($wire, $split) implements Reader {
                private readonly StringReader $source;

                /**
                 * @param non-negative-int $split zero delivers one byte on every read
                 */
                public function __construct(
                    string $wire,
                    private int $split,
                ) {
                    $this->source = new StringReader($wire);
                }

                public function read(int $max): ?string
                {
                    $bytes = $this->source->read(min($max, max(1, $this->split)));

                    if ($this->split !== 0) {
                        $this->split = PHP_INT_MAX;
                    }

                    return $bytes;
                }
            };
            $output = new RecordingWriter();
            $paths = [];
            $connection = new Connection($input, $output, $config);
            $connection->run(serverContext(), static function (Request $request) use (&$paths) {
                $paths[] = $request->uri->getRawPath();

                return $request->echo();
            });
            Assert::same(['/first', '/second'], $paths);
            Assert::same($expected, withoutResponseDate($output->bytes));
        }
    }

    public function aRepeatedHeadLeavesItsNewBodyAndTheNextRequestInTheBuffer(): void
    {
        $head = "POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 2\r\n\r\n";
        $last = "POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 3\r\n\r\n";
        $input = new TimedReader([[null, $head . 'ab'], [null, $head . 'cd' . $last . 'xyz']]);
        $output = new RecordingWriter();
        $connection = new Connection($input, $output, new Config('/test.sock'));
        $connection->run(serverContext(), static fn(Request $request) => $request->echo());

        $short = "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\n";
        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: $short . 'ab' . $short . 'cd' . "HTTP/1.1 200 OK\r\nContent-Length: 3\r\n\r\nxyz",
        );
    }

    public function collectsChunkedRequestsAcrossEveryBodySplit(): void
    {
        $head = "POST / HTTP/1.1\r\nHost: local\r\nTransfer-Encoding: chunked\r\n\r\n";
        $body = "2\r\nab\r\n0\r\n\r\n";
        $next = $head . "1;ext\r\nc\r\n1\r\nd\r\n0\r\nX-End: yes\r\n\r\n";

        for ($split = 0; $split <= \strlen($body); ++$split) {
            $input = new TimedReader([
                [null, $head . substr($body, 0, $split)],
                [null, substr($body, $split) . $next],
            ]);
            $output = new RecordingWriter();
            $connection = new Connection($input, $output, new Config('/test.sock'));
            $connection->run(serverContext(), static function (Request $request) {
                $bytes = $request->body->readBytes(limit: 2);

                return new Response(body: $bytes . $request->body->trailers()->get('x-end'));
            });

            Assert::same(
                actual: withoutResponseDate($output->bytes),
                expected: "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nab"
                    . "HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\ncdyes",
            );
        }
    }

    public function sendsContinueBeforeCollectingABufferedChunk(): void
    {
        $wire = "POST / HTTP/1.1\r\nHost: local\r\nExpect: 100-continue\r\nTransfer-Encoding: chunked\r\n\r\n"
            . "1\r\nx\r\n0\r\n\r\n";
        $output = new RecordingWriter();
        $connection = new Connection(new StringReader($wire), $output, new Config('/test.sock'));
        $connection->run(serverContext(), static function (Request $request) use ($output) {
            $bytes = $request->body->readBytes();
            Assert::same($output->bytes, "HTTP/1.1 100 Continue\r\n\r\n");

            return new Response(body: $bytes);
        });

        Assert::string($output->bytes)->endsWith("\r\n\r\nx");
    }

    public function writesBufferedEchoBeforeTheNextRequest(): void
    {
        $input = new StringReader("POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 3\r\n\r\none"
            . "POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 3\r\n\r\ntwo");
        $output = new RecordingWriter();
        $connection = new Connection($input, $output, new Config('/test.sock'));
        $connection->run(serverContext(), static fn(Request $request) => $request->echo());

        $head = "HTTP/1.1 200 OK\r\nContent-Length: 3\r\n\r\n";
        Assert::same(withoutResponseDate($output->bytes), $head . 'one' . $head . 'two');
        Assert::same($output->writes, 2);
    }

    public function matchingResponseFieldsCanAcquireTrailers(): void
    {
        $request = "GET / HTTP/1.1\r\nHost: local\r\n\r\n";
        $input = new StringReader($request . $request);
        $output = new RecordingWriter();
        $requests = 0;
        $connection = new Connection($input, $output, new Config('/test.sock'));
        $connection->run(serverContext(), static function () use (&$requests) {
            if (++$requests === 1) {
                return new Response(body: 'a');
            }

            return new Response(body: new InMemory('a', new Headers(['X-End' => 'yes'])));
        });

        Assert::same($output->writes, 3);
        Assert::same(withoutResponseDate($output->bytes), "HTTP/1.1 200 OK\r\nContent-Length: 1\r\n\r\na"
            . "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n1\r\na\r\n0\r\nX-End: yes\r\n\r\n");
    }

    public function sendsTheFinalHeadWhenTheFirstBufferedChunkFails(): void
    {
        $input = new StringReader("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
        $output = new RecordingWriter();
        $body = new Gzip()->encode(new InMemory('content'));
        $body->close();
        Expect::exception(StreamClosed::class);

        try {
            $connection = new Connection($input, $output, new Config('/test.sock'));
            $connection->run(serverContext(), static fn() => new Response(body: $body));
        } finally {
            Assert::same(withoutResponseDate($output->bytes), "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n");
            Assert::same($output->writes, 1);
        }
    }

    /**
     * @param ?positive-int $size
     */
    #[DataSet([null])]
    #[DataSet([1])]
    public function sendsTheHeadWhenTheBodyStopsBeingBufferedDuringReframing(?int $size): void
    {
        $output = new RecordingWriter();
        $source = new Chunks(static function () use ($output) {
            Assert::true(str_contains($output->bytes, "Connection: close\r\n\r\n"));

            yield 'a';
        });
        $body = new StubBodyReader($source, $size);
        $clock = new class ($body) implements ClockInterface {
            private int $reads = 0;

            public function __construct(
                private readonly StubBodyReader $body,
            ) {}

            public function now(): \DateTimeImmutable
            {
                if (++$this->reads === 2) {
                    $this->body->isBuffered = false;
                }

                return new \DateTimeImmutable('@0');
            }
        };
        $connection = new Connection(
            input: new StringReader("POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 2\r\n\r\nx"),
            output: $output,
            config: new Config('/test.sock'),
            clock: $clock,
        );
        $connection->run(serverContext(), static fn() => new Response(body: $body));
        Assert::false($body->isBuffered);
    }

    public function sendsTheHeadAndFirstChunkBeforeWaitingForMore(): void
    {
        $exchange = new class implements Reader, Writer {
            private int $reads = 0;

            public string $output = '';

            public function read(int $max): string
            {
                if (++$this->reads === 1) {
                    return "POST / HTTP/1.1\r\nHost: local\r\nConnection: close\r\nTransfer-Encoding: chunked\r\n\r\n";
                }

                $head = "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n";

                if ($this->reads === 2) {
                    Assert::same(withoutResponseDate($this->output), $head);

                    return "1\r\na\r\n";
                }

                Assert::same(3, $this->reads);
                Assert::same(withoutResponseDate($this->output), $head . "1\r\na\r\n");

                return "1\r\nb\r\n0\r\n\r\n";
            }

            public function write(string $bytes): void
            {
                $this->output .= $bytes;
            }
        };

        $connection = new Connection($exchange, $exchange, new Config('/test.sock'));
        $connection->run(serverContext(), static fn(Request $request) => $request->echo());
        Assert::true(str_ends_with($exchange->output, "1\r\na\r\n1\r\nb\r\n0\r\n\r\n"));
    }

    /**
     * @param array<non-empty-string, string> $headers
     */
    #[DataSet([['content-length' => '7'], 'hello', "Content-Length: 7\r\n"])]
    #[DataSet([[], 'hello', "Content-Length: 5\r\n"])]
    #[DataSet([['trailer' => 'X-End'], '', ''])]
    public function headSendsOnlyRepresentationMetadataBeforeTheNextGet(array $headers, string $body, string $metadata): void
    {
        $input = new StringReader("HEAD / HTTP/1.1\r\nHost: local\r\n\r\nGET / HTTP/1.1\r\nHost: local\r\n\r\n");
        $output = new RecordingWriter();
        $connection = new Connection($input, $output, new Config('/test.sock'));
        $connection->run(serverContext(), static fn(Request $request) => $request->method === Method::HEAD
            ? new Response(headers: $headers, body: $body)
            : new Response(body: 'hello'));

        Assert::same($output->writes, 2);
        Assert::same(
            withoutResponseDate($output->bytes),
            "HTTP/1.1 200 OK\r\n{$metadata}\r\nHTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello",
        );
    }

    public function writesLargeStringBodiesInBoundedBlocks(): void
    {
        $body = str_repeat('a', 65536) . 'tail';
        $output = new RecordingWriter();
        $connection = new Connection(
            input: new StringReader("GET / HTTP/1.1\r\nHost: local\r\n\r\n"),
            output: $output,
            config: new Config('/test.sock'),
        );
        $connection->run(serverContext(), static fn() => new Response(body: $body));

        Assert::same($output->writes, 3);
        Assert::same(withoutResponseDate($output->bytes), "HTTP/1.1 200 OK\r\nContent-Length: 65540\r\n\r\n{$body}");
    }

    public function partiallyReadInMemoryBodyCommitsOnlyTheAvailableBytes(): void
    {
        $input = new StringReader("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
        $output = new RecordingWriter();
        $body = new InMemory('abc');
        $body->read(1);
        Expect::exception(ReadFailed::class);

        try {
            $connection = new Connection($input, $output, new Config('/test.sock'));
            $connection->run(serverContext(), static fn() => new Response(body: $body));
        } finally {
            Assert::same(withoutResponseDate($output->bytes), "HTTP/1.1 200 OK\r\nContent-Length: 3\r\n\r\nbc");
        }
    }

    public function http10EndsUnknownLengthResponseAtConnectionClose(): void
    {
        $input = new StringReader("GET / HTTP/1.0\r\nConnection: keep-alive\r\n\r\nGET /next HTTP/1.0\r\n\r\n");
        $output = new RecordingWriter();
        $body = new PrefixedBodyReader(new InMemory('hello'));
        $connection = new Connection($input, $output, new Config('/test.sock'));
        $connection->run(serverContext(), static fn() => new Response(body: $body));
        Assert::same("HTTP/1.0 200 OK\r\n\r\n!hello", withoutResponseDate($output->bytes));
    }
}
