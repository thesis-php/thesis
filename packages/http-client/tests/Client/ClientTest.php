<?php

declare(strict_types=1);

namespace Thesis\Http\Client;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\TimedOut;
use Thesis\Http\BodyReader;
use Thesis\Http\BodyReader\Chunks;
use Thesis\Http\Client;
use Thesis\Http\Client\Middleware\FollowRedirects;
use Thesis\Http\Client\Middleware\Pipeline;
use Thesis\Http\Client\Stub\CallbackMiddleware;
use Thesis\Http\ContentCoding\DecodingFailed;
use Thesis\Http\Headers;
use Thesis\Http\Internal\Http1\MalformedMessage;
use Thesis\Io\Buffer;
use Thesis\Io\ReadFailed;
use Thesis\Io\StreamClosed;
use Thesis\Net\Certificate;
use Thesis\Net\ClientTls;
use Thesis\Net\ServerTls;
use Thesis\Net\Socket;
use Thesis\Net\SocketListener;
use Time\Duration;
use Uri\Rfc3986\Uri;
use function Thesis\Async\async;
use function Thesis\Async\timeout;
use const Thesis\Http\EMPTY_BODY;

#[Test]
final class ClientTest
{
    public function resolvesDefaultAndExplicitPortsAndClosesUploadsOnConnectionFailure(): void
    {
        $destinations = [];
        $failed = new \RuntimeException('Connection refused.');
        $client = new Client(connector: static function (string $host, int $port, ?ClientTls $tls) use (&$destinations, $failed) {
            $destinations[] = [$host, $port, $tls !== null];

            throw $failed;
        });

        foreach (['http://example.org', 'https://example.org', 'http://example.org:0', 'https://example.org:65535'] as $uri) {
            $upload = new Chunks(['a']);
            $request = new Request('POST', $uri, body: $upload);
            Assert::same(self::thrown(static fn() => $client->send($request)), $failed);
            Assert::instanceOf(self::thrown(static fn() => $upload->read(1)), StreamClosed::class);
        }
        Assert::same($destinations, [['example.org', 80, false], ['example.org', 443, true], ['example.org', 0, false], ['example.org', 65535, true]]);
    }

    public function rejectsUnsupportedRequestDestinationsBeforeConnecting(): void
    {
        $client = new Client(connector: static fn() => throw new \LogicException('Unexpected connection.'));

        foreach ([['GET', 'ftp://example.org/'], ['CONNECT', 'https://example.org/'], ['GET', 'http://user@example.org/']] as [$method, $uri]) {
            $request = new Request($method, $uri);
            Assert::instanceOf(self::thrown(static fn() => $client->send($request)), \ValueError::class);
        }
    }

    public function anUnrequestedProtocolSwitchClosesTheSocketAndReleasesItsSlot(): void
    {
        [$first, $peer] = Socket::pair();
        [$second, $other] = Socket::pair();
        $peer->write("HTTP/1.1 101 Switching Protocols\r\n\r\n");
        $other->write("HTTP/1.1 204 No Content\r\n\r\n");
        $sockets = [$first, $second];
        $client = new Client(config: new Config(maxConnectionsPerOrigin: 1), connector: static function () use (&$sockets) {
            return array_shift($sockets) ?? throw new \LogicException('Unexpected connection.');
        });
        $request = new Request('GET', 'http://example.test');
        $error = self::thrown(static fn() => $client->send($request));
        Assert::instanceOf($error, MalformedMessage::class);
        Assert::true($first->isClosed);
        Assert::same(timeout(Duration::fromSeconds(1), static fn() => $client->send($request))->status, 204);
        $peer->close();
        $other->close();
    }

    public function collectsTheResponseOnceEvenWhenItFails(): void
    {
        $response = new Response(200, body: new BodyReader\Bytes('{"n":2}'));
        Assert::same($response->body->readJson(limit: 7), ['n' => 2]);
        Assert::instanceOf(self::thrown($response->body->readBytes(...)), \LogicException::class);
        $empty = new Response(204);
        Assert::same($empty->body->readBytes(limit: 0), '');
        Assert::instanceOf(self::thrown($empty->body->takeReader(...)), \LogicException::class);
        Assert::same(new Response(204)->body->readBytes(), '');

        $source = new Chunks(['abcd']);
        $large = new Response(200, body: $source);
        Assert::instanceOf(self::thrown(static fn() => $large->body->readBytes(3)), \OverflowException::class);
        Assert::instanceOf(self::thrown(static fn() => $source->read(1)), StreamClosed::class);
        Assert::instanceOf(self::thrown($large->body->getIterator(...)), \LogicException::class);
        $invalid = new Response(200, body: new BodyReader\Bytes('{'));
        Assert::instanceOf(self::thrown($invalid->body->readJson(...)), \JsonException::class);
        Assert::true($invalid->body->isClaimed);
        Assert::instanceOf(self::thrown($invalid->body->readBytes(...)), \LogicException::class);
    }

    public function iteratingTheResponseBodyKeepsTrailersForEveryCopy(): void
    {
        $first = str_repeat('a', 8192);
        $response = new Response(200, body: new BodyReader\Bytes($first . 'b', ['x-end' => 'yes']));
        $copy = clone $response;
        Assert::same($copy->body, $response->body);
        Assert::false(new \ReflectionClass($response->body)->isCloneable());
        $chunks = [];

        foreach ($response->body as $chunk) {
            $chunks[] = $chunk;
        }

        Assert::same($chunks, [$first, 'b']);
        Assert::same($copy->body->trailers()->get('x-end'), 'yes');
        Assert::instanceOf(self::thrown($copy->body->drain(...)), \LogicException::class);
    }

    public function takingTheReaderExcludesCollectionAcrossResponseCopies(): void
    {
        $response = new Response(200, body: new Chunks(['xab']));
        $copy = clone $response;
        $reader = $response->body->takeReader();
        Assert::true($copy->body->isClaimed);
        Assert::same($reader->read(1), 'x');
        Assert::instanceOf(self::thrown($copy->body->readBytes(...)), \LogicException::class);
        Assert::instanceOf(self::thrown($copy->body->trailers(...)), \LogicException::class);
        $copy->body->close();
        unset($response, $copy);
        Assert::same($reader->read(2), 'ab');
        $reader->close();
    }

    public function openingChunksClaimsTheResponseImmediately(): void
    {
        $response = new Response(200, body: new BodyReader\Bytes('abc', ['x-end' => 'yes']));
        Assert::false($response->body->isClaimed);
        $chunks = $response->body->getIterator(chunkSize: 2);
        Assert::true($response->body->isClaimed);
        Assert::instanceOf(self::thrown($response->body->takeReader(...)), \LogicException::class);
        Assert::same(iterator_to_array($chunks), ['ab', 'c']);
        Assert::same($response->body->trailers()->get('x-end'), 'yes');
    }

    public function followsARelativeRedirectAndReadsCompressedJsonOnOneSlot(): void
    {
        timeout(Duration::fromSeconds(2), static fn() => async(static function (Group $group) {
            [$socket, $peer] = Socket::pair();
            $group->task(static function () use ($peer) {
                $buffer = new Buffer();
                $buffer->fillUntil($peer, "\r\n\r\n");
                Assert::string($buffer->drain())->contains('POST /v1/start');
                $peer->write("HTTP/1.1 303 See Other\r\nLocation: ../end\r\nContent-Length: 0\r\n\r\n");
                $buffer->fillUntil($peer, "\r\n\r\n");
                $headers = $buffer->drain();
                Assert::string($headers)->contains('GET /end HTTP/1.1')->contains('Accept-Encoding: gzip, deflate');
                $bytes = gzencode('{"ok":true}');
                \assert($bytes !== false);
                $size = dechex(\strlen($bytes));
                $peer->write("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nContent-Encoding: gzip\r\n\r\n");
                $peer->write("{$size}\r\n{$bytes}\r\n0\r\nX-End: yes\r\n\r\n");
            });
            $client = new Client(
                config: new Config(maxConnectionsPerOrigin: 1),
                middleware: [new FollowRedirects()],
                connector: static fn() => $socket,
            );
            $response = $client->send(new Request('POST', 'http://example.test/v1/start'));
            Assert::null($response->headers->get('content-encoding'));
            Assert::same($response->body->readJson(), ['ok' => true]);
            Assert::same($response->body->trailers()->get('x-end'), 'yes');
        }));
    }

    public function aConcurrentCollectionLeavesTheFirstResponseReadAlive(): void
    {
        $response = new Response(200, body: new Chunks(static function () {
            \Fiber::suspend();
            yield 'body';
        }));
        $first = new \Fiber($response->body->readBytes(...));
        $first->start();
        Assert::instanceOf(self::thrown($response->body->readBytes(...)), \LogicException::class);
        $first->resume();
        Assert::same($first->getReturn(), 'body');
    }

    public function aRedirectToGetDropsPartialUploadMetadata(): void
    {
        $endpoint = new CallbackMiddleware(static function (Request $request) {
            if ($request->method === 'PUT') {
                return new Response(303, ['Location' => '/result']);
            }

            Assert::same($request->method, 'GET');
            Assert::same($request->headers->toArray(), ['x-trace' => ['1']]);

            return new Response(204);
        });
        $client = new Client(middleware: [new FollowRedirects(), $endpoint]);
        $response = $client->send(new Request(
            method: 'PUT',
            uri: 'https://example.test/upload',
            headers: ['Content-Range' => 'bytes 0-1/10', 'Content-Disposition' => 'attachment', 'Content-Type' => 'text/plain',
                'Content-Encoding' => 'gzip', 'Content-Language' => 'en', 'Content-Location' => '/source',
                'Content-Digest' => 'old', 'Repr-Digest' => 'old', 'Expect' => '100-continue', 'Trailer' => 'x-end', 'X-Trace' => '1'],
            body: 'ab',
        ));
        Assert::same($response->status, 204);
    }

    public function equivalentHostsShareTheConnectorAndRedirectOrigin(): void
    {
        timeout(Duration::fromSeconds(2), static fn() => async(static function (Group $group) {
            [$socket, $peer] = Socket::pair();
            $group->task(static function () use ($peer) {
                $buffer = new Buffer();
                $buffer->fillUntil($peer, "\r\n\r\n");
                Assert::string($buffer->drain())->contains("Host: localhost\r\n");
                $peer->write("HTTP/1.1 307 Redirect\r\nLocation: http://localhost/end\r\nContent-Length: 0\r\n\r\n");
                $buffer->fillUntil($peer, "\r\n\r\n");
                Assert::string($buffer->drain())->contains("X-Token: value\r\n");
                $peer->write("HTTP/1.1 204 No Content\r\n\r\n");
            });
            $hosts = [];
            $client = new Client(
                middleware: [new FollowRedirects()],
                connector: static function (string $host) use ($socket, &$hosts) {
                    $hosts[] = $host;

                    return $socket;
                },
            );
            $response = $client->send(new Request('GET', 'http://%6cocalhost/start', ['X-Token' => 'value']));
            Assert::same($response->status, 204);
            Assert::same($hosts, ['localhost']);
        }));
    }

    public function idleSocketsBelongToOneSchemeHostAndPort(): void
    {
        timeout(Duration::fromSeconds(2), static fn() => async(static function (Group $group) {
            $opened = 0;
            $client = new Client(connector: static function () use ($group, &$opened) {
                [$socket, $peer] = Socket::pair();
                $id = ++$opened;
                $group->daemon(static function () use ($peer, $id) {
                    $buffer = new Buffer();

                    while (($bytes = $peer->read(8192)) !== null) {
                        $buffer->write($bytes);

                        while ($buffer->readUntil("\r\n\r\n") !== null) {
                            $peer->write("HTTP/1.1 204 No Content\r\nX-Peer: {$id}\r\n\r\n");
                        }
                    }
                });

                return $socket;
            });

            foreach (['http://one.test:443' => '1', 'https://one.test' => '2', 'http://one.test' => '3',
                'http://two.test' => '4', 'http://one.test:80' => '3', 'https://one.test:443' => '2'] as $uri => $id) {
                Assert::same($client->send(new Request('GET', $uri))->headers->get('x-peer'), $id);
            }
            Assert::same($opened, 4);
            $group->cancelChildren();
        }));
    }

    public function withHeaderReplacesAllValuesOnTheCopy(): void
    {
        $request = new Request('GET', 'https://example.test', ['Accept' => '*/*']);
        $copy = $request->withHeader(name: 'Accept', values: ['application/json', 'text/plain']);

        Assert::same($copy->headers->all('Accept'), ['application/json', 'text/plain']);
        Assert::same($request->headers->all('Accept'), ['*/*']);
    }

    public function takingABodyReservesTheAttemptBeforeCallingItsFactory(): void
    {
        $calls = 0;
        $request = new Request('POST', 'https://example.test', body: static function () use (&$calls) {
            if (++$calls === 1) {
                \Fiber::suspend();
            }

            return new BodyReader\Bytes('abc');
        });
        $copy = $request->withHeader('x-copy', 'yes');
        $take = new \Fiber($request->takeBody(...));
        $take->start();
        Assert::instanceOf(self::thrown($copy->takeBody(...)), \LogicException::class);
        $replay = $copy->tryReplay();
        \assert($replay !== null);
        Assert::same($calls, 1);
        Assert::same($replay->headers->get('x-copy'), 'yes');
        $copy->closeBody();
        Assert::same($replay->takeBody()->read(3), 'abc');
        $take->resume();
        $first = $take->getReturn();
        \assert($first instanceof BodyReader\Bytes);
        Assert::same($first->read(3), 'abc');
        Assert::same($calls, 2);
    }

    public function redirectsOpenAFreshUploadOnlyWhenPreservingTheBody(): void
    {
        $opened = 0;
        $bodyFactory = static function () use (&$opened) {
            ++$opened;

            return new BodyReader\Bytes('payload');
        };
        $endpoint = new CallbackMiddleware(static function (Request $request) use (&$opened) {
            $body = $request->takeBody();

            try {
                if ($request->method === 'GET') {
                    Assert::null($body->read(1));
                    Assert::same($opened, 3);

                    return new Response(204);
                }

                Assert::same($request->method, 'PUT');
                Assert::same($body->read(7), 'payload');

                return match ($opened) {
                    1 => new Response(307, ['Location' => '/second']),
                    2 => new Response(308, ['Location' => '/third']),
                    default => new Response(303, ['Location' => '/done']),
                };
            } finally {
                $body->close();
            }
        });
        $client = new Client(middleware: [new FollowRedirects(), $endpoint]);
        $request = new Request('PUT', 'https://example.test', body: $bodyFactory);
        Assert::same($opened, 0);
        Assert::same($client->send($request)->status, 204);
        Assert::null($request->withBody(new BodyReader\Bytes('different'))->tryReplay());
    }

    public function aBodyFactoryFailureReleasesTheIntermediateResponse(): void
    {
        $redirectBody = new Chunks(['redirect']);
        $redirect = new Response(307, ['Location' => '/next'], $redirectBody);
        $endpoint = new CallbackMiddleware(static function (Request $request) use ($redirect) {
            $request->takeBody()->close();

            return $redirect;
        });
        $error = new \RuntimeException('Cannot reopen upload.');
        $opened = 0;
        $request = new Request('POST', 'https://example.test', body: static function () use (&$opened, $error) {
            if (++$opened === 1) {
                return new BodyReader\Bytes('payload');
            }

            throw $error;
        });
        $client = new Client(middleware: [new FollowRedirects(), $endpoint]);

        Assert::same(self::thrown(static fn() => $client->send($request)), $error);
        Assert::instanceOf(self::thrown(static fn() => $redirectBody->read(1)), StreamClosed::class);
    }

    public function redirectDropsHeadersAcrossOriginsAndKeepsAStreamed307Readable(): void
    {
        $exchange = new CallbackMiddleware(static function (Request $request) {
            if ($request->uri->getRawHost() === 'first.test') {
                return new Response(307, ['Location' => 'https://second.test/'], new BodyReader\Bytes('redirect'));
            }

            Assert::same($request->headers->isEmpty, true);
            Assert::same($request->method, 'PUT');
            Assert::same($request->takeBody()->read(7), 'payload');

            return new Response(204);
        });
        $client = new Client(middleware: [new FollowRedirects(), $exchange]);
        $uri = 'https://first.test/';
        $headers = ['X-Api-Key' => 'secret'];
        Assert::same($client->send(new Request('PUT', $uri, $headers, 'payload'))->status, 204);
        $response = $client->send(new Request('PUT', $uri, $headers, new Chunks(['payload'])));
        Assert::same($response->status, 307);
        Assert::same($response->body->readBytes(), 'redirect');
    }

    public function decodedOverflowReleasesTheSlotAndExplicitEncodingReturnsWireBytes(): void
    {
        timeout(Duration::fromSeconds(2), static fn() => async(static function (Group $group) {
            [$socket, $peer] = Socket::pair();
            $compressed = gzcompress('long');
            \assert($compressed !== false);
            $group->task(static function () use ($peer, $compressed) {
                foreach ([1, 2] as $attempt) {
                    $buffer = new Buffer();
                    $buffer->fillUntil($peer, "\r\n\r\n");
                    $length = \strlen($compressed);
                    $peer->write("HTTP/1.1 200 OK\r\nContent-Length: {$length}\r\nContent-Encoding: deflate\r\n\r\n{$compressed}");
                }
            });
            $client = new Client(
                config: new Config(maxConnectionsPerOrigin: 1, maxDecodedBytes: 3),
                connector: static fn() => $socket,
            );
            $request = new Request('GET', 'http://example.test');
            $response = $client->send($request);
            Assert::instanceOf(self::thrown($response->body->readBytes(...)), DecodingFailed::class);
            $raw = $client->send($request->withHeader('Accept-Encoding', 'deflate'));
            Assert::same($raw->headers->get('content-encoding'), 'deflate');
            Assert::same($raw->headers->get('content-length'), (string) \strlen($compressed));
            Assert::same($raw->body->readBytes(), $compressed);
        }));
    }

    public function deadlinesCancelAQueuedRequestAndAnIncompleteDownload(): void
    {
        [$first, $peer] = Socket::pair();
        [$second, $other] = Socket::pair();
        $peer->write("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nx");
        $other->write("HTTP/1.1 204 No Content\r\n\r\n");
        $sockets = [$first, $second];
        $client = new Client(config: new Config(maxConnectionsPerOrigin: 1), connector: static function () use (&$sockets) {
            return array_shift($sockets) ?? throw new \LogicException();
        });
        $request = new Request('GET', 'http://example.test');
        $response = $client->send($request);
        $limit = Duration::fromMilliseconds(5);
        $sendError = self::thrown(static fn() => timeout($limit, static fn() => $client->send($request)));
        Assert::instanceOf($sendError, TimedOut::class);
        $reader = $response->body->takeReader();
        Assert::same($reader->read(1), 'x');
        $readError = self::thrown(static fn() => timeout($limit, static fn() => $reader->read(1)));
        Assert::instanceOf($readError, TimedOut::class);
        Assert::instanceOf(self::thrown(static fn() => $reader->read(1)), StreamClosed::class);
        Assert::same(timeout(Duration::fromSeconds(1), static fn() => $client->send($request))->status, 204);
    }

    public function cancellingAnUploadClosesItsReaderAndReleasesTheSlot(): void
    {
        [$first, $peer] = Socket::pair();
        [$second, $other] = Socket::pair();
        $other->write("HTTP/1.1 204 No Content\r\n\r\n");
        $sockets = [$first, $second];
        $client = new Client(config: new Config(maxConnectionsPerOrigin: 1), connector: static function () use (&$sockets) {
            return array_shift($sockets) ?? throw new \LogicException();
        });
        $upload = new Chunks(static function () {
            yield 'first';
            \Thesis\Async\delay(Duration::fromSeconds(10));
            yield 'last';
        });
        $uri = 'http://example.test';
        $request = new Request('POST', $uri, body: $upload);
        $error = self::thrown(static fn() => timeout(Duration::fromMilliseconds(10), static fn() => $client->send($request)));
        Assert::instanceOf($error, TimedOut::class);
        Assert::instanceOf(self::thrown(static fn() => $upload->read(1)), StreamClosed::class);
        $peer->close();
        Assert::same($client->send(new Request('GET', $uri))->status, 204);
    }

    public function returnsTheLastRedirectWithItsBodyAtTheLimit(): void
    {
        $exchange = new CallbackMiddleware(static fn(Request $request) => new Response(
            status: 302,
            headers: ['Location' => $request->uri->getRawPath() . '/next'],
            body: new BodyReader\Bytes($request->uri->getRawPath()),
        ));
        $client = new Client(middleware: [new FollowRedirects(limit: 1), $exchange]);
        Assert::same($client->send(new Request('GET', 'https://example.test/start'))->body->readBytes(), '/start/next');
    }

    public function middlewareCanForwardModifiedRequestsAndShortCircuit(): void
    {
        $outer = new CallbackMiddleware(static function (Request $request, Pipeline $pipeline) {
            $first = $pipeline->proceed($request->withHeader('X-Attempt', 'first'));
            Assert::same($first->headers->get('attempt'), 'first');

            return $pipeline->proceed($request->withHeader('X-Attempt', 'second'));
        });
        $saved = null;
        $inner = new CallbackMiddleware(static function (Request $request, Pipeline $pipeline) use (&$saved) {
            $saved = $pipeline;

            return new Response(202, ['attempt' => $request->headers->get('X-Attempt') ?? 'missing']);
        });
        $request = new Request('GET', 'http://example.test');
        $response = new Client(middleware: [$outer, $inner])->send($request);
        Assert::same($response->headers->get('attempt'), 'second');
        Assert::null($request->headers->get('X-Attempt'));
        \assert($saved instanceof Pipeline);
        Assert::same(self::thrown(static fn() => $saved->proceed($request))->getMessage(), 'The middleware invocation has ended.');
    }

    public function proceedingOwnsTheForwardedUploadUntilTheInnerLayerReturns(): void
    {
        $outer = null;
        $body = new Chunks(['forwarded']);
        $layers = static function () use (&$outer, $body) {
            yield 'layer' => new CallbackMiddleware(static function (Request $request, Pipeline $next) use (&$outer, $body) {
                $outer = $next;
                $forwarded = $request->withBody($body);
                $response = $next->proceed($forwarded);
                Assert::instanceOf(self::thrown($forwarded->takeBody(...)), \LogicException::class);

                return $response;
            });
            yield 'layer' => new CallbackMiddleware(static function (Request $request) use (&$outer) {
                \assert($outer instanceof Pipeline);

                if ($request->headers->has('X-Reentry')) {
                    return new Response(500);
                }
                $error = self::thrown(static fn() => $outer->proceed($request->withHeader('X-Reentry', '1')));
                Assert::same($error->getMessage(), 'The next handler is already running.');

                return new Response(204);
            });
        };
        $send = Pipeline::wrap(static fn() => new Response(500), $layers());
        Assert::same($send(new Request('GET', 'http://example.test'))->status, 204);
        Assert::instanceOf(self::thrown(static fn() => $body->read(1)), StreamClosed::class);
    }

    public function derivedClientsShareTheSocketAndKeepTheirMiddlewareOrder(): void
    {
        timeout(Duration::fromSeconds(2), static fn() => async(static function (Group $group) {
            [$socket, $peer] = Socket::pair();
            $group->task(static function () use ($peer) {
                foreach (['abcCdef', 'abcCde', 'cCde', 'cC'] as $order) {
                    $buffer = new Buffer();
                    $buffer->fillUntil($peer, "\r\n\r\n");
                    Assert::string($buffer->drain())->contains("X-Order: {$order}\r\n");
                    $peer->write("HTTP/1.1 204 No Content\r\n\r\n");
                }
            });
            $layer = static fn(string $id) => new CallbackMiddleware(static function (Request $request, Pipeline $pipeline) use ($id) {
                $order = ($request->headers->get('X-Order') ?? '') . $id;

                return $pipeline->proceed($request->withHeader('X-Order', $order));
            });
            $connections = 0;
            $middleware = static function () use ($layer) {
                yield 'layer' => $layer('c');
                yield 'layer' => $layer('C');
            };
            $base = new Client(middleware: $middleware(), connector: static function () use ($socket, &$connections) {
                ++$connections;

                return $socket;
            });
            $appended = $base->withAppendedMiddleware($layer('d'), $layer('e'));
            $derived = $appended->withPrependedMiddleware($layer('a'), $layer('b'));
            $request = new Request('GET', 'http://example.test');

            foreach ([$derived->withAppendedMiddleware($layer('f')), $derived, $appended, $base] as $client) {
                Assert::same($client->send($request)->status, 204);
            }

            Assert::same($connections, 1);
        }));
    }

    public function aShortCircuitClosesTheUploadAndConsumesItsHandoff(): void
    {
        $upload = new Chunks(['payload']);
        $request = new Request('POST', 'http://example.test', body: $upload);
        $copy = $request->withUri('https://example.test');
        $retained = null;
        $stop = new CallbackMiddleware(static function (Request $attempt) use (&$retained) {
            $retained = $attempt;

            return new Response(403);
        });
        $client = new Client(middleware: [$stop]);
        Assert::same($client->send($copy)->status, 403);
        Assert::instanceOf($retained, Request::class);
        Assert::instanceOf(self::thrown($retained->takeBody(...)), \LogicException::class);
        Assert::true(self::thrown(static fn() => $upload->read(1)) instanceof StreamClosed);
        Assert::true(self::thrown(static fn() => $client->send($request)) instanceof \LogicException);
    }

    #[DataSet(['close'])]
    #[DataSet(['dropResponse'])]
    #[DataSet(['dropIterator'])]
    #[DataSet(['dropReader'])]
    public function releasingAnUnreadResponseFreesTheOnlySlot(string $release): void
    {
        [$first, $peer] = Socket::pair();
        [$second, $other] = Socket::pair();
        $peer->write("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\n");
        $other->write("HTTP/1.1 204 No Content\r\n\r\n");
        $sockets = [$first, $second];
        $client = new Client(config: new Config(maxConnectionsPerOrigin: 1), connector: static function () use (&$sockets) {
            return array_shift($sockets) ?? throw new \LogicException();
        });
        $request = new Request('GET', 'http://example.test');
        $response = $client->send($request);

        if ($release === 'close') {
            $response->body->close();
            Assert::true($response->body->isClaimed);
            Assert::instanceOf(self::thrown($response->body->takeReader(...)), \LogicException::class);
        } elseif ($release === 'dropResponse') {
            unset($response);
        } else {
            $consumer = $release === 'dropReader' ? $response->body->takeReader() : $response->body->getIterator();
            Assert::false($first->isClosed);
            unset($consumer);
        }

        Assert::true($first->isClosed);
        Assert::same($client->send($request)->status, 204);
        Assert::same($sockets, []);
    }

    public function reusesTheConnectionAfterEachMessageBoundary(): void
    {
        timeout(Duration::fromSeconds(3), static fn() => async(static function (Group $group) {
            $listener = SocketListener::listen('127.0.0.1', 0);
            $group->task(static function () use ($listener) {
                $peer = $listener->accept() ?? throw new \LogicException();

                foreach ([
                    "HTTP/1.1 200 OK\r\nContent-Length: 1\r\n\r\nx",
                    "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n1\r\ny\r\n0\r\nX-End: yes\r\n\r\n",
                    "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n1\r\nz\r\n0\r\nX-End: drained\r\n\r\n",
                    "HTTP/1.1 204 No Content\r\n\r\n",
                    "HTTP/1.1 200 OK\r\nContent-Length: 7\r\n\r\n",
                    "HTTP/1.1 304 Not Modified\r\nContent-Length: 0\r\n\r\n",
                    "HTTP/1.1 200 OK\r\nConnection: close\r\nContent-Length: 0\r\n\r\n",
                ] as $wire) {
                    $buffer = new Buffer();
                    $buffer->fillUntil($peer, "\r\n\r\n");
                    Assert::string($buffer->drain())->notContains('Connection: close');
                    $peer->write($wire);
                }

                Assert::null($peer->read(1));
                $peer->close();

                $next = $listener->accept() ?? throw new \LogicException();
                new Buffer()->fillUntil($next, "\r\n\r\n");
                $next->write("HTTP/1.1 200 OK\r\nConnection: close\r\n\r\nlast");
                $next->close();
                $listener->close();
            });

            $client = new Client();
            $uri = new Uri("http://{$listener->address}/");
            $first = $client->send(new Request('GET', $uri))->body->takeReader();
            Assert::same($first->read(1), 'x');
            $second = $client->send(new Request('GET', $uri))->body->takeReader();
            $first->close();
            Assert::same($second->read(1), 'y');
            Assert::null($second->read(1));
            Assert::same($second->trailers()->get('x-end'), 'yes');
            $third = $client->send(new Request('GET', $uri));
            Assert::instanceOf(self::thrown($third->body->trailers(...)), \LogicException::class);
            $third->body->drain();
            Assert::instanceOf(self::thrown($third->body->readBytes(...)), \LogicException::class);
            Assert::same($client->send(new Request('GET', $uri))->status, 204);
            Assert::same($third->body->trailers()->get('x-end'), 'drained');
            Assert::same($second->trailers()->get('x-end'), 'yes');
            $head = $client->send(new Request('HEAD', $uri));
            Assert::same($head->headers->get('content-length'), '7');
            $headBody = $head->body->takeReader();
            Assert::same($headBody, EMPTY_BODY);
            Assert::null($headBody->read(1));
            $notModified = $client->send(new Request('GET', $uri));
            Assert::same($notModified->status, 304);
            Assert::same($notModified->headers->get('content-length'), '0');
            Assert::null($notModified->body->takeReader()->read(1));
            Assert::same($client->send(new Request('GET', $uri))->status, 200);
            $last = $client->send(new Request('GET', $uri))->body->takeReader();
            Assert::false($last->mayHaveTrailers);
            Assert::same($last->read(8192), 'last');
            Assert::true($last->trailers()->isEmpty);
            Assert::null($last->read(1));
        }));
    }

    public function repeatsAFailedReadAndKeepsEofAfterAConnectionDelimitedBody(): void
    {
        foreach ([true, false] as $truncated) {
            [$socket, $peer] = Socket::pair();
            $framing = $truncated ? "Content-Length: 2\r\n" : '';
            $peer->write("HTTP/1.1 200 OK\r\n{$framing}\r\na");
            $peer->closeWrite();
            $client = new Client(connector: static fn() => $socket);
            $body = $client->send(new Request('GET', 'http://example.test'))->body->takeReader();
            Assert::same($body->read(1), 'a');

            if ($truncated) {
                $error = self::thrown(static fn() => $body->read(1));
                Assert::instanceOf($error, ReadFailed::class);
                Assert::same(self::thrown(static fn() => $body->read(1)), $error);
            } else {
                Assert::null($body->read(1));
                Assert::null($body->read(1));
            }
            Assert::true($socket->isClosed);
            $peer->close();
        }
    }

    public function keepsAnUnreadBodyExclusiveAndReplacesAnIdleConnectionClosedByThePeer(): void
    {
        timeout(Duration::fromSeconds(3), static fn() => async(static function (Group $group) {
            $listener = SocketListener::listen('127.0.0.1', 0);
            $group->task(static function () use ($listener) {
                $first = $listener->accept() ?? throw new \LogicException();
                new Buffer()->fillUntil($first, "\r\n\r\n");
                $first->write("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nab");

                foreach ([201, 202] as $status) {
                    $other = $listener->accept() ?? throw new \LogicException();
                    new Buffer()->fillUntil($other, "\r\n\r\n");
                    $other->write("HTTP/1.1 {$status}\r\nContent-Length: 0\r\n\r\n");
                    $other->close();
                }

                $first->close();
                $listener->close();
            });

            $client = new Client();
            $uri = new Uri("http://{$listener->address}/");
            $first = $client->send(new Request('GET', $uri))->body->takeReader();
            Assert::same($first->read(1), 'a');
            Assert::same($client->send(new Request('GET', $uri))->status, 201);
            Assert::same($client->send(new Request('GET', $uri))->status, 202);
            Assert::same($first->read(1), 'b');
        }));
    }

    public function earlyFinalResponseStopsUpload(): void
    {
        [$socket, $peer] = Socket::pair();
        $upload = new Chunks(static function () {
            yield 'first';
            \Thesis\Async\delay(Duration::fromSeconds(30));
            yield 'late';
        });
        timeout(Duration::fromSeconds(2), static fn() => async(static function (Group $group) use ($peer, $socket, $upload) {
            $group->task(static function () use ($peer) {
                $buffer = new Buffer();
                $buffer->fillUntil($peer, 'first');
                $peer->write("HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\n\r\n");
                Assert::null($peer->read(1));
            });
            $client = new Client(connector: static fn() => $socket);
            Assert::same($client->send(new Request('POST', 'http://example.test', body: $upload))->status, 403);
        }));
    }

    public function finishesAChunkedUploadBeforeReusingTheSocket(): void
    {
        timeout(Duration::fromSeconds(2), static fn() => async(static function (Group $group) {
            [$socket, $peer] = Socket::pair();
            $block = str_repeat('x', 8192);
            $trailer = str_repeat('a', 1024 * 1024) . str_repeat('b', 1024 * 1024);
            $group->task(static function () use ($peer, $block, $trailer) {
                $buffer = new Buffer();
                $buffer->fillUntil($peer, "\r\n\r\n");
                $buffer->readUntil("\r\n\r\n");
                $expected = "2000\r\n{$block}\r\n1\r\ny\r\n0\r\nX-End: {$trailer}\r\n\r\n";
                $buffer->fill($peer, \strlen($expected));
                Assert::same(hash('sha256', $buffer->read(\strlen($expected))), hash('sha256', $expected));
                $peer->write("HTTP/1.1 204 No Content\r\n\r\n");
                $buffer->fillUntil($peer, "\r\n\r\n");
                $peer->write("HTTP/1.1 204 No Content\r\n\r\n");
            });
            $connections = 0;
            $client = new Client(connector: static function () use ($socket, &$connections) {
                ++$connections;

                return $socket;
            });
            $uri = 'http://example.test/upload';
            $upload = new Chunks(static function () use ($block, $trailer) {
                yield $block . 'y';

                return new Headers(['X-End' => $trailer]);
            });
            Assert::same($client->send(new Request('PUT', $uri, body: $upload))->status, 204);
            Assert::same($client->send(new Request('GET', $uri))->status, 204);
            Assert::same($connections, 1);
        }));
    }

    public function earlyFinalResponseDuringAPartialWriteKeepsTheBodyReadable(): void
    {
        timeout(Duration::fromSeconds(2), static fn() => async(static function (Group $group) {
            [$socket, $peer] = Socket::pair();
            $head = "HTTP/1.1 413 Content Too Large\r\nContent-Length: 4\r\n\r\n";
            $group->task(static function () use ($peer, $head) {
                $buffer = new Buffer();
                $buffer->fillUntil($peer, 'X-End: ');
                $peer->write($head . 'oops');
            });
            $upload = new Chunks(static function () {
                yield 'data';

                return new Headers(['X-End' => str_repeat('x', 2_000_000)]);
            });
            $client = new Client(
                config: new Config(maxResponseHeadBytes: \strlen($head)),
                connector: static fn() => $socket,
            );
            $response = $client->send(new Request('POST', 'http://example.test', body: $upload));
            Assert::same($response->status, 413);
            Assert::same($response->body->readBytes(), 'oops');
        }));
    }

    /**
     * @param list<non-empty-string> $protocols
     */
    #[DataSet([[]])]
    #[DataSet([['http/1.1']])]
    #[DataSet([['h2']])]
    public function sendsAnHttpsPostOnlyOverASupportedProtocol(array $protocols): void
    {
        $file = tempnam(sys_get_temp_dir(), 'thesis-client-');
        \assert($file !== false);

        try {
            self::writeCertificate($file);
            timeout(Duration::fromSeconds(2), static fn() => async(static function (Group $group) use ($file, $protocols) {
                $listener = SocketListener::listen('127.0.0.1', 0);
                $group->task(static function () use ($listener, $file, $protocols) {
                    $socket = $listener->accept() ?? throw new \LogicException();
                    $socket->enableTls(new ServerTls(certificate: new Certificate($file), alpnProtocols: $protocols));

                    if ($protocols === ['h2']) {
                        Assert::null($socket->read(1));

                        return;
                    }
                    $buffer = new Buffer();
                    $buffer->fillUntil($socket, "\r\n\r\n");
                    $buffer->readUntil("\r\n\r\n");
                    $buffer->fill($socket, 7);
                    Assert::same($buffer->read(7), 'payload');
                    $socket->write("HTTP/1.1 204 No Content\r\n\r\n");
                });
                $client = new Client(config: new Config(tls: new ClientTls(peerName: 'localhost', caFile: $file, alpnProtocols: $protocols)));
                $request = new Request('POST', "https://{$listener->address}/", body: 'payload');

                if ($protocols === ['h2']) {
                    Assert::same(self::thrown(static fn() => $client->send($request))->getMessage(), 'The server negotiated an unsupported protocol.');

                    return;
                }
                Assert::same($client->send($request)->status, 204);
            }));
        } finally {
            @unlink($file);
        }
    }

    /**
     * @param callable(): mixed $fn
     */
    private static function thrown(callable $fn): \Throwable
    {
        try {
            $fn();
        } catch (\Throwable $exception) {
            return $exception;
        }

        Assert::fail('Nothing was thrown.');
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
