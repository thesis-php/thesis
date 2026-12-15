<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Dispatcher;
use Thesis\Http\ContentCoding\Gzip;
use Thesis\Http\Server;
use Thesis\Http\Server\Config\AcceptorEndpoint;
use Thesis\Http\Server\Config\TcpEndpoint;
use Thesis\Http\Server\Config\TrustedProxy;
use Thesis\Http\Server\Config\UnixEndpoint;
use Thesis\Http\Server\Router\Route;
use Thesis\Http\Server\Stub\TextErrorHandler;
use Thesis\Http\Status;
use Thesis\Io\Buffer;
use Thesis\Io\WriteFailed;
use Thesis\Net\Acceptor;
use Thesis\Net\Certificate;
use Thesis\Net\ClientTls;
use Thesis\Net\InetAddress;
use Thesis\Net\ListenFailed;
use Thesis\Net\ServerTls;
use Thesis\Net\TlsFailed;
use Thesis\Time\FrozenClock;
use function Thesis\Async\async;
use function Thesis\Async\delay;
use function Thesis\Async\timeout;
use function Thesis\Async\timeoutOr;
use function Thesis\Http\thrown;
use function Thesis\Http\withoutResponseDate;
use function Thesis\Net\connect;
use function Thesis\Net\listen;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
final class ServerTest
{
    public function trustsOnlyTheConfiguredPeerAddress(): void
    {
        $proxy = TrustedProxy::xForwardedFrom('2001:db8::1');

        Assert::true($proxy->matches(new InetAddress('2001:0db8:0:0:0:0:0:1', 443)));
        Assert::false($proxy->matches(new InetAddress('2001:db8::2', 443)));
    }

    public function selectsBuiltInOrExplicitRequestDecoders(): void
    {
        timeout(sec(2), static fn() => async(static function (Group $group) {
            foreach ([
                [null, 'deflate', 204],
                [null, 'gzip', 204],
                [[], 'deflate', 415],
                [[new Gzip()], 'deflate', 415],
            ] as [$decoders, $coding, $status]) {
                $handler = static function (Request $request) {
                    Assert::same($request->body->readBytes(), 'upload');

                    return new Response(204);
                };
                $server = new Server(new Config(0), $handler, decoders: $decoders);
                $server->start($group);
                $address = $server->address;
                \assert($address instanceof InetAddress);
                $socket = connect('127.0.0.1', $address->port);

                try {
                    $body = $coding === 'gzip' ? gzencode('upload') : gzcompress('upload');
                    \assert($body !== false);
                    $length = \strlen($body);
                    $socket->write("POST / HTTP/1.1\r\nHost: local\r\nContent-Encoding: {$coding}\r\n"
                        . "Content-Length: {$length}\r\nConnection: close\r\n\r\n{$body}");
                    $response = '';

                    while (($chunk = $socket->read(8192)) !== null) {
                        $response .= $chunk;
                    }

                    Assert::string($response)->startsWith("HTTP/1.1 {$status} ");

                    if ($status === 415) {
                        $accepted = $decoders === [] ? '' : 'gzip';
                        Assert::string(strtolower($response))->contains("accept-encoding: {$accepted}\r\n");
                    }
                } finally {
                    $socket->close();
                    $server->stop();
                }
            }
        }));
    }

    public function resolvesProxyHeadersForEachRequestOnOneConnection(): void
    {
        timeout(sec(2), static fn() => async(static function (Group $group) {
            $endpoint = new TcpEndpoint(
                address: new InetAddress('127.0.0.1', 0),
                trustedProxy: TrustedProxy::xForwardedFrom('127.0.0.1'),
            );
            $seen = [];
            $firstContext = null;
            $handler = static function (Request $request, Context $context) use (&$seen, &$firstContext) {
                $firstContext ??= $context;
                Assert::same($context, $firstContext);
                $seen[] = [$request->uri->toRawString(), $request->clientIp, (string) $request->remoteAddress];

                return new Response();
            };
            $server = new Server(new Config($endpoint), $handler);
            $server->start($group);
            $address = $server->address;
            \assert($address instanceof InetAddress);
            $socket = connect('127.0.0.1', $address->port);

            try {
                $peer = $socket->localAddress;
                $head = "GET /path?q=1 HTTP/1.1\r\nHost: example.com\r\n";
                $socket->write(
                    $head . "X-Forwarded-For: 192.0.2.1\r\nX-Forwarded-Proto: https\r\n\r\n"
                    . $head . "X-Forwarded-For: 2001:db8::1\r\nX-Forwarded-Proto: http\r\n\r\n"
                    . $head . "\r\n",
                );
                $bytes = '';

                while (($chunk = $socket->read(8192)) !== null) {
                    $bytes .= $chunk;
                }

                Assert::true(str_contains($bytes, '400 Bad Request'));
                Assert::same($seen, [
                    ['https://example.com/path?q=1', '192.0.2.1', (string) $peer],
                    ['http://example.com/path?q=1', '2001:db8::1', (string) $peer],
                ]);
            } finally {
                $socket->close();
                $server->stop();
            }
        }));
    }

    public function disconnectCancelsAWaitingHandlerAfterItsRequestBody(): void
    {
        foreach ([
            "GET / HTTP/1.1\r\nHost: local\r\n\r\n",
            "POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 1\r\n\r\nx",
            "POST / HTTP/1.1\r\nHost: local\r\nTransfer-Encoding: chunked\r\n\r\n1\r\nx\r\n0\r\n\r\n",
        ] as $wire) {
            timeout(sec(2), static fn() => async(static function (Group $group) use ($wire) {
                /** @var Deferred<null> */
                $entered = new Deferred();
                /** @var Deferred<Event\RequestEnded> */
                $ended = new Deferred();
                $payload = null;
                $server = new Server(
                    config: new Config(0),
                    handler: static function (Request $request) use ($entered, &$payload) {
                        $entered->complete(null);

                        if ($request->method === 'POST') {
                            // Leave the final byte for the body reader while the watcher receives the half-close.
                            delay(ms(20));
                            $payload = $request->body->readBytes();
                        }

                        delay(sec(3600));

                        return new Response();
                    },
                    dispatcher: new Dispatcher([static function (Event\RequestEnded $event) use ($ended) {
                        $ended->complete($event);
                    }]),
                );
                $server->start($group);
                $address = $server->address;
                \assert($address instanceof InetAddress);
                $client = connect('127.0.0.1', $address->port);
                $client->write($wire);
                $entered->await();
                $client->closeWrite();
                $event = $ended->await();
                $client->close();
                Assert::same($payload, str_starts_with($wire, 'POST') ? 'x' : null);
                Assert::null($event->response);
                Assert::null($event->status);
                Assert::false($event->isResponseWritten);
                $server->stop();
            }));
        }
    }

    public function datesResponsesWithTheServerClock(): void
    {
        timeout(sec(2), static fn() => async(static function (Group $group) {
            $clock = new FrozenClock(new \DateTimeImmutable('2000-01-01T03:00:00+03:00'));
            $server = new Server(
                config: new Config(0),
                handler: static function () use ($clock) {
                    $clock->advance(sec(1));

                    return new Response(body: 'ok');
                },
                clock: $clock,
            );
            $server->start($group);
            $address = $server->address;
            \assert($address instanceof InetAddress);
            $client = connect('127.0.0.1', $address->port);

            try {
                $client->write(str_repeat("GET / HTTP/1.1\r\nHost: local\r\n\r\n", 2) . "invalid\r\n\r\n");
                $bytes = '';

                while (($chunk = $client->read(8192)) !== null) {
                    $bytes .= $chunk;
                }

                Assert::same(
                    actual: $bytes,
                    expected: "HTTP/1.1 200 OK\r\nDate: Sat, 01 Jan 2000 00:00:01 GMT\r\nContent-Length: 2\r\n\r\nok"
                        . "HTTP/1.1 200 OK\r\nDate: Sat, 01 Jan 2000 00:00:02 GMT\r\nContent-Length: 2\r\n\r\nok"
                        . "HTTP/1.1 400 Bad Request\r\nDate: Sat, 01 Jan 2000 00:00:02 GMT\r\n"
                        . "Content-Length: 0\r\nConnection: close\r\n\r\n",
                );
            } finally {
                $client->close();
                $server->stop();
            }
        }));
    }

    public function keepsAPipelinedRequestSentWhileTheHandlerWaits(): void
    {
        timeout(sec(2), static fn() => async(static function (Group $group) {
            /** @var Deferred<null> */
            $entered = new Deferred();
            $server = new Server(
                config: new Config(0),
                handler: static function (Request $request) use ($entered) {
                    $path = $request->uri->getRawPath();

                    if ($path === '/first') {
                        $entered->complete(null);
                        delay(ms(250));
                    }

                    return new Response(body: $path);
                },
            );
            $server->start($group);
            $address = $server->address;
            \assert($address instanceof InetAddress);
            $client = connect('127.0.0.1', $address->port);

            try {
                $client->write("GET /first HTTP/1.1\r\nHost: local\r\n\r\n");
                $entered->await();
                $client->write("GET /second HTTP/1.1\r\nHost: local\r\nConnection: close\r\n\r\n");
                $client->closeWrite();
                $bytes = '';

                while (($chunk = $client->read(8192)) !== null) {
                    $bytes .= $chunk;
                }

                Assert::same(substr_count($bytes, 'HTTP/1.1 200 OK'), 2);
                Assert::true(str_contains($bytes, '/firstHTTP/1.1'));
                Assert::true(str_ends_with($bytes, '/second'));
            } finally {
                $client->close();
                $server->stop();
            }
        }));
    }

    public function observesTheServerConnectionRouteAndExchange(): void
    {
        timeout(sec(2), static fn() => async(static function (Group $group) {
            $events = [];
            $handled = null;
            $observe = static function (object $event) use (&$events) {
                $events[] = $event;
            };
            $server = new Server(
                config: new Config(0),
                handler: new Router([new Route('GET', '/{id}', static function (Request $request) use (&$handled) {
                    $handled = $request;

                    return new Response(Status::NO_CONTENT);
                })]),
                dispatcher: new Dispatcher([$observe]),
                requestIdGenerator: new RequestIdGenerator\FromHeader(
                    name: 'X-Correlation-Id',
                    fallback: new RequestIdGenerator\Sequential(),
                ),
            );
            $server->start($group);
            $address = $server->address;
            \assert($address instanceof InetAddress);
            $client = connect('127.0.0.1', $address->port);

            try {
                $client->write(
                    "HEAD /42 HTTP/1.1\r\nHost: local\r\nX-Correlation-Id: upstream-42\r\n\r\n"
                    . "GET /no/match HTTP/1.1\r\nHost: local\r\nX-Correlation-Id: first\r\n"
                    . "x-correlation-id: second\r\nConnection: close\r\n\r\n",
                );

                while ($client->read(8192) !== null);
            } finally {
                $client->close();
                $server->stop();
            }

            Assert::same(array_map(get_class(...), $events), [
                Event\ServerStarted::class,
                Event\ConnectionAccepted::class,
                Event\RequestStarted::class,
                Event\RouteMatched::class,
                Event\RequestEnded::class,
                Event\RequestStarted::class,
                Event\RequestEnded::class,
                Event\ConnectionClosed::class,
                Event\ServerStopping::class,
                Event\ServerStopped::class,
            ]);
            $ready = $events[0] ?? null;
            \assert($ready instanceof Event\ServerStarted);
            Assert::equals($ready->address, $address);
            Assert::false($ready->isTlsEnabled);
            $stopping = $events[8] ?? null;
            \assert($stopping instanceof Event\ServerStopping);
            Assert::same($stopping->connections, 0);
            Assert::equals($stopping->timeout, sec(5));
            $stopped = $events[9] ?? null;
            \assert($stopped instanceof Event\ServerStopped);
            Assert::same($stopped->forcedConnections, 0);
            $route = $events[3] ?? null;
            \assert($route instanceof Event\RouteMatched);
            Assert::same($route->request->method, 'HEAD');
            Assert::same($route->match->route->pattern, '/{id}');
            $started = $events[2] ?? null;
            \assert($started instanceof Event\RequestStarted);
            $ended = $events[4] ?? null;
            \assert($ended instanceof Event\RequestEnded);
            Assert::same('upstream-42', $started->request->id);
            Assert::same($handled, $route->request);
            Assert::same($route->request, $started->request);
            Assert::same($ended->request, $started->request);

            Assert::same($ended->status, Status::NO_CONTENT);
            Assert::same($ended->response?->status, Status::NO_CONTENT);
            Assert::true($ended->isResponseWritten);
            $missing = $events[6] ?? null;
            \assert($missing instanceof Event\RequestEnded);
            Assert::same(['first', 'second'], $missing->request->headers->all('x-correlation-id'));
            Assert::same('1', $missing->request->id);
            Assert::same($missing->status, Status::NOT_FOUND);
        }));
    }

    public function routerUsesTheServersErrorHandler(): void
    {
        timeout(sec(2), static fn() => async(static function (Group $group) {
            $server = new Server(new Config(0), new Router([]), errorHandler: new TextErrorHandler());
            $server->start($group);
            $address = $server->address;
            \assert($address instanceof InetAddress);
            $client = connect('127.0.0.1', $address->port);

            try {
                $client->write("GET /missing HTTP/1.1\r\nHost: local\r\nConnection: close\r\n\r\n");
                $bytes = '';

                while (($chunk = $client->read(8192)) !== null) {
                    $bytes .= $chunk;
                }

                Assert::same(
                    actual: withoutResponseDate($bytes),
                    expected: "HTTP/1.1 404 Not Found\r\nContent-Length: 7\r\nConnection: close\r\n\r\nGET 404",
                );
            } finally {
                $client->close();
                $server->stop();
            }
        }));
    }

    public function aClientThatStopsReadingExpiresAtTheWriteDeadline(): void
    {
        timeout(sec(2), static fn() => async(static function (Group $group) {
            /** @var Deferred<\Throwable> */
            $failure = new Deferred();
            /** @var Deferred<Event\RequestEnded> */
            $exchange = new Deferred();
            $onFinish = static function (Event\RequestEnded $event) use ($exchange) {
                $exchange->complete($event);
            };
            $observe = static function (Event\ConnectionHandlingFailed $event) use ($failure) {
                $failure->complete($event->error);
            };
            $server = new Server(
                config: new Config(0, idleTimeout: sec(5), writeTimeout: ms(20)),
                handler: static fn() => new Response(body: str_repeat('x', 16 * 1024 * 1024)),
                dispatcher: new Dispatcher([$observe, $onFinish]),
            );
            $server->start($group);
            $address = $server->address;
            \assert($address instanceof InetAddress);
            $client = connect('127.0.0.1', $address->port);

            try {
                $client->write("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
                $error = $failure->await();
                Assert::instanceOf($error, WriteFailed::class);
                $finished = $exchange->await();
                Assert::same($finished->status, Status::OK);
                Assert::same($finished->response?->status, Status::OK);
                Assert::false($finished->isResponseWritten);
                Assert::same('The response write did not complete in time.', $error->getMessage());
            } finally {
                $client->close();
                $server->stop();
            }
        }));
    }

    public function drainsAnActiveResponseWhenTheListenerClosesAtCapacity(): void
    {
        timeout(sec(2), static fn() => async(static function (Group $group) {
            /** @var Deferred<Request> */
            $entered = new Deferred();
            /** @var Deferred<null> */
            $release = new Deferred();
            $server = new Server(
                config: new Config(endpoints: [
                    new TcpEndpoint(new InetAddress('127.0.0.1', 0), maxConnections: 1),
                    new TcpEndpoint(new InetAddress('127.0.0.1', 0)),
                ]),
                handler: static function (Request $request) use ($entered, $release) {
                    $entered->complete($request);
                    $release->await();

                    return new Response(Status::NO_CONTENT);
                },
            );
            $server->start($group);
            $address = $server->address;
            \assert($address instanceof InetAddress);

            $client = connect('127.0.0.1', $address->port);

            try {
                $client->write("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
                $request = $entered->await();
                Assert::same((string) $address, (string) $request->localAddress);
                Assert::same((string) $client->localAddress, (string) $request->remoteAddress);
                Assert::null($request->tls);

                /** @var Deferred<null> */
                $waiting = new Deferred();
                $stopped = $group->task(static function () use ($server, $waiting) {
                    $waiting->complete(null);
                    $server->stop();
                });
                $waiting->await();
                Assert::null($server->address);
                Assert::same($server->addresses, []);
                Assert::false($stopped->isDone);
                $release->complete(null);
                $stopped->await();
                $server->stop();

                $buffer = new Buffer();
                $buffer->fillUntil($client, "\r\n\r\n");
                Assert::same(
                    "HTTP/1.1 204 No Content\r\nConnection: close",
                    withoutResponseDate((string) $buffer->readUntil("\r\n\r\n")),
                );
                Assert::null($client->read(1));
            } finally {
                if (!$release->isDone) {
                    $release->complete(null);
                }
                $server->stop();
                $client->close();
            }
        }));
    }

    public function cancelsAStalledHandlerWhenShutdownExpires(): void
    {
        timeout(sec(2), static fn() => async(static function (Group $group) {
            /** @var Deferred<null> */
            $entered = new Deferred();
            /** @var Deferred<int> */
            $forced = new Deferred();
            $onStop = static function (Event\ServerStopped $event) use ($forced) {
                $forced->complete($event->forcedConnections);
            };
            $server = new Server(
                config: new Config(0, shutdownTimeout: ms(10)),
                handler: static function () use ($entered) {
                    $entered->complete(null);
                    delay(sec(10));

                    return new Response(Status::NO_CONTENT);
                },
                dispatcher: new Dispatcher([$onStop]),
            );
            $server->start($group);
            $address = $server->address;
            \assert($address instanceof InetAddress);
            $client = connect('127.0.0.1', $address->port);

            try {
                $client->write("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
                $entered->await();
                $server->stop();

                Assert::same($forced->await(), 1);
                Assert::null($client->read(1));
            } finally {
                $server->stop();
                $client->close();
            }
        }));
    }

    public function waitsForCapacityBeforeStartingAnotherConnection(): void
    {
        timeout(sec(2), static fn() => async(static function (Group $group) {
            /** @var Deferred<null> */
            $entered = new Deferred();
            /** @var Deferred<null> */
            $release = new Deferred();
            /** @var Deferred<null> */
            $next = new Deferred();
            $server = new Server(
                config: new Config(
                    maxConnections: 2,
                    endpoints: [new TcpEndpoint(new InetAddress('127.0.0.1', 0), maxConnections: 1)],
                ),
                handler: static function (Request $request) use ($entered, $release, $next) {
                    if ($request->uri->getRawPath() === '/first') {
                        $entered->complete(null);
                        $release->await();
                    } else {
                        $next->complete(null);
                    }

                    return new Response(Status::NO_CONTENT);
                },
            );
            $server->start($group);
            $address = $server->address;
            \assert($address instanceof InetAddress);
            $first = connect('127.0.0.1', $address->port);
            $second = connect('127.0.0.1', $address->port);

            try {
                $first->write("GET /first HTTP/1.1\r\nHost: local\r\nConnection: close\r\n\r\n");
                $entered->await();
                $second->write("GET /next HTTP/1.1\r\nHost: local\r\n\r\n");
                delay(ms(10));
                Assert::false($next->isDone);

                $release->complete(null);
                $next->await();
            } finally {
                $server->stop();
                $first->close();
                $second->close();
            }
        }));
    }

    public function observesHandlerFailuresAndAcceptsAnotherConnection(): void
    {
        timeout(sec(2), static fn() => async(static function (Group $group) {
            /** @var Deferred<\Throwable> */
            $failure = new Deferred();
            $error = new \RuntimeException('Handler failed.');
            /** @var Deferred<Event\RequestEnded> */
            $exchange = new Deferred();
            $onFinish = static function (Event\RequestEnded $event) use ($exchange) {
                if ($event->request->uri->getRawPath() === '/fail') {
                    $exchange->complete($event);
                }
            };
            $observe = static function (Event\ConnectionHandlingFailed $event) use ($failure) {
                $failure->complete($event->error);

                throw new \RuntimeException('Error logger failed.');
            };
            $server = new Server(
                config: new Config(new InetAddress('127.0.0.1', 0)),
                handler: static function (Request $request) use ($error) {
                    if ($request->uri->getRawPath() === '/fail') {
                        throw $error;
                    }

                    return new Response(Status::NO_CONTENT);
                },
                dispatcher: new Dispatcher([$observe, $onFinish]),
            );
            $server->start($group);
            $address = $server->address;
            \assert($address instanceof InetAddress);
            $failed = connect('127.0.0.1', $address->port);
            $client = connect('127.0.0.1', $address->port);

            $log = tempnam(sys_get_temp_dir(), 'thesis-http-');
            \assert($log !== false);
            $previousLog = ini_set('error_log', $log);
            \assert($previousLog !== false);

            try {
                $failed->write("GET /fail HTTP/1.1\r\nHost: local\r\n\r\n");
                Assert::same($error, $failure->await());
                $finished = $exchange->await();
                Assert::same($finished->status, Status::INTERNAL_SERVER_ERROR);
                Assert::same($finished->response?->status, Status::INTERNAL_SERVER_ERROR);
                Assert::same($finished->response->headers->get('content-type'), 'text/html; charset=utf-8');
                Assert::true($finished->isResponseWritten);
                $client->write("GET / HTTP/1.1\r\nHost: local\r\n\r\n");

                $buffer = new Buffer();
                $buffer->fillUntil($client, "\r\n\r\n");
                Assert::same('HTTP/1.1 204 No Content', withoutResponseDate((string) $buffer->readUntil("\r\n\r\n")));

                $server->stop();
                Assert::null($client->read(1));

                $record = file_get_contents($log);
                \assert($record !== false);
                Assert::true(str_contains($record, Event\ConnectionHandlingFailed::class));
                Assert::true(str_contains($record, 'RuntimeException "Error logger failed."'));
                Assert::true(str_contains($record, 'RuntimeException "Handler failed."'));
            } finally {
                ini_set('error_log', $previousLog);
                @unlink($log);
                $failed->close();
                $server->stop();
                $client->close();
            }
        }));
    }

    public function rejectsASecondRun(): void
    {
        async(static function (Group $group) {
            $server = new Server(new Config(new InetAddress('127.0.0.1', 0)), static fn() => new Response());
            $server->start($group);

            Expect::exception(\LogicException::class);
            $server->start($group);
        });
    }

    public function rejectsConcurrentStartupWhileTheAcceptorFactoryWaits(): void
    {
        timeout(sec(2), static fn() => async(static function (Group $group) {
            /** @var Deferred<null> */
            $entered = new Deferred();
            /** @var Deferred<null> */
            $release = new Deferred();
            $endpoint = new AcceptorEndpoint(static function () use ($entered, $release) {
                $entered->complete(null);
                $release->await();

                return listen('127.0.0.1', 0);
            });
            $server = new Server(new Config($endpoint), static fn() => new Response());
            Assert::false($entered->isDone);

            $starting = $group->task(static fn() => $server->start($group));
            $entered->await();
            $error = thrown(static fn() => $server->start($group));
            Assert::instanceOf($error, \LogicException::class);
            Assert::same($error->getMessage(), 'The server has already started.');
            Assert::instanceOf(thrown($server->stop(...)), \LogicException::class);

            $release->complete(null);
            $starting->await();
            Assert::instanceOf($server->address, InetAddress::class);
            $server->stop();
        }));
    }

    public function releasesEarlierAcceptorsAndCanRetryAfterAFactoryFailure(): void
    {
        async(static function (Group $group) {
            /** @var list<Acceptor> */
            $opened = [];
            $first = new AcceptorEndpoint(static function () use (&$opened) {
                return $opened[] = listen('127.0.0.1', 0);
            });
            $failure = new \RuntimeException('Worker unavailable.');
            $second = new AcceptorEndpoint(static function () use (&$opened, $failure) {
                if (\count($opened) === 1) {
                    throw $failure;
                }

                return listen('127.0.0.1', 0);
            });
            $server = new Server(new Config(endpoints: [$first, $second]), static fn() => new Response());

            Assert::same(thrown(static fn() => $server->start($group)), $failure);
            \assert(isset($opened[0]));
            Assert::true($opened[0]->isClosed);
            Assert::same($server->addresses, []);

            $server->start($group);
            \assert(isset($opened[1]));
            Assert::same($server->address, $opened[1]->address);
            Assert::count($server->addresses, 2);
            $server->stop();
            Assert::true($opened[1]->isClosed);
        });
    }

    public function appliesProxyTrustAndCapacityToASuppliedAcceptor(): void
    {
        timeout(sec(2), static fn() => async(static function (Group $group) {
            $acceptor = listen('127.0.0.1', 0);
            $endpoint = new AcceptorEndpoint(
                factory: static fn() => $acceptor,
                maxConnections: 1,
                trustedProxy: TrustedProxy::xForwardedFrom('127.0.0.1'),
            );
            $server = new Server(
                config: new Config($endpoint, maxConnections: 2),
                handler: static fn(Request $request) => new Response(body: $request->clientIp ?? ''),
            );
            $server->start($group);
            $address = $acceptor->address;
            \assert($address instanceof InetAddress);
            $first = connect('127.0.0.1', $address->port);
            $second = connect('127.0.0.1', $address->port);

            try {
                $wire = "GET / HTTP/1.1\r\nHost: local\r\n"
                    . "X-Forwarded-For: 192.0.2.1\r\nX-Forwarded-Proto: http\r\n\r\n";
                $first->write($wire);
                $buffer = new Buffer();
                $buffer->fillUntil($first, '192.0.2.1');
                $second->write($wire);
                Assert::same(timeoutOr(ms(10), static fn() => $second->read(1), 'waiting'), 'waiting');

                $first->close();
                $buffer = new Buffer();
                $buffer->fillUntil($second, '192.0.2.1');
                $server->stop();
                Assert::true($acceptor->isClosed);
                Assert::null($second->read(1));
            } finally {
                $first->close();
                $second->close();
                $server->stop();
            }
        }));
    }

    public function endingGroupImmediatelyClosesTheServer(): void
    {
        $server = new Server(new Config(new InetAddress('127.0.0.1', 0)), static fn() => new Response());
        async($server->start(...));
        Assert::null($server->address);
    }

    public function cancellationClosesTheListener(): void
    {
        $server = new Server(new Config(new InetAddress('127.0.0.1', 0)), static fn() => new Response());
        $expired = new \stdClass();
        $result = timeoutOr(
            limit: ms(10),
            body: static fn() => async(static function (Group $group) use ($server) {
                $server->start($group);
                delay(sec(10));
            }),
            default: $expired,
        );

        Assert::same($expired, $result);
        Assert::null($server->address);
    }

    public function bindsOnlyOnRunAndCanRetryAfterBindFailure(): void
    {
        async(static function (Group $group) {
            $occupied = listen('127.0.0.1', 0);
            $address = $occupied->address;
            \assert($address instanceof InetAddress);
            $path = sys_get_temp_dir() . '/http-' . bin2hex(random_bytes(8));
            $server = new Server(
                config: new Config(endpoints: [new UnixEndpoint($path), new TcpEndpoint($address)]),
                handler: static fn() => new Response(),
            );
            $server->stop();
            Assert::null($server->address);

            try {
                $server->start($group);
                Assert::fail('The port is already occupied.');
            } catch (ListenFailed) {
                Assert::false(file_exists($path));
                Assert::same($server->addresses, []);
                Assert::null($server->address);
            } finally {
                $occupied->close();
            }

            $server->start($group);
            Assert::equals($server->addresses[1] ?? null, $address);
            $server->stop();
            Assert::same($server->addresses, []);
        });
    }

    public function createsUnixSocketDuringRunAndRemovesItOnClose(): void
    {
        $path = sys_get_temp_dir() . '/http-' . bin2hex(random_bytes(8));
        $server = new Server(new Config(new UnixEndpoint($path, backlog: 16)), static fn() => new Response());
        Assert::false(file_exists($path));

        async(static function (Group $group) use ($server, $path) {
            $server->start($group);
            Assert::true(file_exists($path));
            $server->stop();
            Assert::false(file_exists($path));
        });
    }

    public function usesHttpsAndRejectsOtherNegotiatedProtocols(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'thesis-http-');
        \assert($file !== false);

        try {
            self::writeCertificate($file);
            $certificate = new Certificate($file);

            timeout(sec(2), static fn() => async(static function (Group $group) use ($certificate) {
                /** @var Deferred<array{?string, ?string}> */
                $received = new Deferred();
                /** @var Deferred<\Throwable> */
                $failure = new Deferred();
                $tls = new ServerTls(certificate: $certificate, alpnProtocols: ['http/1.1', 'h2']);
                $observe = static function (Event\TlsHandshakeFailed $event) use ($failure) {
                    $failure->complete($event->error);
                };
                $server = new Server(
                    config: new Config(endpoints: [
                        new TcpEndpoint(new InetAddress('127.0.0.1', 0)),
                        new TcpEndpoint(new InetAddress('127.0.0.1', 0), tls: $tls),
                    ]),
                    handler: static function (Request $request) use ($received) {
                        if ($request->tls !== null) {
                            $received->complete([$request->uri->getScheme(), $request->tls->alpnProtocol]);
                        }

                        return new Response(Status::NO_CONTENT);
                    },
                    dispatcher: new Dispatcher([$observe]),
                );
                $server->start($group);
                $addresses = $server->addresses;
                \assert(\count($addresses) === 2);
                [$plainAddress, $address] = $addresses;
                \assert($plainAddress instanceof InetAddress);
                $plain = connect('127.0.0.1', $plainAddress->port);
                $plain->write("GET / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
                $buffer = new Buffer();
                $buffer->fillUntil($plain, "\r\n");
                Assert::same($buffer->readUntil("\r\n"), 'HTTP/1.1 204 No Content');
                $plain->close();
                \assert($address instanceof InetAddress);
                $client = connect(
                    host: '127.0.0.1',
                    port: $address->port,
                    tls: new ClientTls(
                        peerName: 'localhost',
                        caFile: $certificate->certFile,
                        alpnProtocols: ['http/1.1'],
                    ),
                );

                try {
                    $client->write("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");
                    Assert::same(['https', 'http/1.1'], $received->await());

                    $unsupported = connect(
                        host: '127.0.0.1',
                        port: $address->port,
                        tls: new ClientTls(
                            peerName: 'localhost',
                            caFile: $certificate->certFile,
                            alpnProtocols: ['h2'],
                        ),
                    );

                    try {
                        Assert::instanceOf($failure->await(), TlsFailed::class);
                        Assert::null($unsupported->read(1));
                    } finally {
                        $unsupported->close();
                    }
                } finally {
                    $server->stop();
                    $client->close();
                }

                $overridden = new Server(
                    config: new Config(
                        tls: new ServerTls(certificate: $certificate, alpnProtocols: ['h2']),
                        endpoints: [
                            new TcpEndpoint(new InetAddress('127.0.0.1', 0), tls: $tls),
                            new AcceptorEndpoint(static fn() => listen('127.0.0.1', 0), tls: $tls),
                        ],
                    ),
                    handler: static fn() => new Response(Status::NO_CONTENT),
                );
                $overridden->start($group);
                Assert::count($overridden->addresses, 2);

                try {
                    foreach ($overridden->addresses as $address) {
                        \assert($address instanceof InetAddress);
                        $client = connect(
                            host: '127.0.0.1',
                            port: $address->port,
                            tls: new ClientTls(
                                peerName: 'localhost',
                                caFile: $certificate->certFile,
                                alpnProtocols: ['http/1.1', 'h2'],
                            ),
                        );

                        try {
                            Assert::same($client->tls?->alpnProtocol, 'http/1.1');
                        } finally {
                            $client->close();
                        }
                    }
                } finally {
                    $overridden->stop();
                }
            }));
        } finally {
            @unlink($file);
        }
    }

    /**
     * @param non-empty-string $file
     */
    private static function writeCertificate(string $file): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        \assert($key instanceof \OpenSSLAsymmetricKey);
        $request = openssl_csr_new(['commonName' => 'localhost'], $key);
        \assert($key instanceof \OpenSSLAsymmetricKey);
        \assert($request instanceof \OpenSSLCertificateSigningRequest);
        $certificate = openssl_csr_sign($request, null, $key, days: 1, serial: 1);
        \assert($certificate instanceof \OpenSSLCertificate);
        $certificateExported = openssl_x509_export($certificate, $certificatePem);
        $keyExported = openssl_pkey_export($key, $keyPem);
        \assert($certificateExported && $keyExported && \is_string($certificatePem) && \is_string($keyPem));
        $written = file_put_contents($file, $certificatePem . $keyPem);
        \assert($written !== false);
    }
}
