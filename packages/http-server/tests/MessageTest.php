<?php

declare(strict_types=1);

namespace Thesis\Http;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Http\BodyReader\Chunks;
use Thesis\Http\Internal\Http1\ChunkedReader;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;
use Thesis\Http\Server\Stub\CallbackReader;
use Thesis\Http\Server\Stub\StubBodyReader;
use Thesis\Io\Buffer;
use Thesis\Io\Reader;
use Thesis\Io\ReadFailed;
use Thesis\Io\StreamClosed;
use Uri\Rfc3986\Uri;
use function Thesis\Http\Internal\collectBody;

#[Test]
final class MessageTest
{
    public function exposesRequestCookiesAndAppendsSeparateSetCookieLines(): void
    {
        $request = new Request('GET', '/', ['Cookie' => 'theme=dark']);
        Assert::same($request->cookies->get('theme'), 'dark');

        $theme = new SetCookie('theme', 'light');
        $session = SetCookie::expire('session', path: '/admin', domain: 'example.org');
        $response = Response::seeOther('/settings')->withAddedCookie($theme);
        $expired = $response->withAddedCookie($session);
        Assert::same($response->headers->all('set-cookie'), [$theme->toString()]);
        Assert::same($expired->headers->all('set-cookie'), [$theme->toString(), $session->toString()]);
    }

    public function acceptsHeaderArraysForMessages(): void
    {
        $fields = ['Content-Type' => 'text/custom', 'X-Test' => ['a', 'b']];

        foreach ([
            new Request('GET', '/', $fields),
            new Response(headers: $fields),
            new Response()->withHeaders($fields),
        ] as $message) {
            Assert::same($message->headers->get('content-type'), 'text/custom');
            Assert::same($message->headers->all('x-test'), ['a', 'b']);
        }
    }

    public function readsQueryParametersUsingPhpArraySyntax(): void
    {
        $raw = 'tag=a&tag=b&filter%5Btags%5D%5B%5D=c+d&filter%5Btags%5D%5B%5D=e%2Bf';
        $request = new Request('GET', '/search?' . $raw);
        Assert::same($request->query, ['tag' => 'b', 'filter' => ['tags' => ['c d', 'e+f']]]);
        Assert::same($request->uri->getRawQuery(), $raw);
        Assert::same(new Request('GET', '/')->query, []);
    }

    public function jsonResponseEncodesValuesAndSetsTheMediaType(): void
    {
        $response = Response::json(['id' => 42], status: Status::CREATED);
        Assert::same($response->status, Status::CREATED);
        Assert::same($response->headers->get('content-type'), 'application/json');
        Assert::same(collectBody($response->takeBody()), '{"id":42}');
        Expect::exception(\JsonException::class);
        Response::json(NAN);
    }

    public function textResponseAcceptsStringsAndReaders(): void
    {
        $response = Response::text('Café');
        Assert::same($response->status, Status::OK);
        Assert::same($response->headers->get('content-type'), 'text/plain; charset=utf-8');
        Assert::same(collectBody($response->takeBody()), 'Café');

        $body = new BodyReader\Bytes('Created');
        $response = Response::text($body, status: Status::CREATED);
        Assert::same($response->status, Status::CREATED);
        Assert::same($response->takeBody(), $body);
    }

    public function htmlResponseKeepsTheSuppliedBody(): void
    {
        $body = new BodyReader\Bytes('<p>Hello</p>');
        $response = Response::html($body);
        Assert::same($response->status, Status::OK);
        Assert::same($response->headers->get('content-type'), 'text/html; charset=utf-8');
        Assert::same($response->takeBody(), $body);
    }

    public function redirectsSetTheLocationAndHaveAnEmptyBody(): void
    {
        $location = '/new?path=a%2Fb#section';

        foreach ([
            301 => Response::movedPermanently($location),
            302 => Response::found($location),
            303 => Response::seeOther($location),
            307 => Response::temporaryRedirect($location),
            308 => Response::permanentRedirect($location),
        ] as $status => $response) {
            Assert::same($response->status, $status);
            Assert::same($response->headers->all('location'), [$location]);
            Assert::same($response->takeBody(), EMPTY_BODY);
        }
    }

    public function eventStreamAcceptsArraysGeneratorsAndFactories(): void
    {
        $chunk = "data: hello\n\n";
        $factory = static function () use ($chunk) {
            yield $chunk;
        };

        foreach ([[$chunk], $factory(), $factory] as $chunks) {
            $response = Response::eventStream($chunks);
            Assert::same($response->status, 200);
            Assert::same($response->headers->get('content-type'), 'text/event-stream');
            Assert::same($response->headers->get('cache-control'), 'no-cache');
            Assert::same(collectBody($response->takeBody()), $chunk);
        }
    }

    public function factoryResponsesShareHeadersAndAppendFieldLines(): void
    {
        Assert::same(Response::html('a')->headers, Response::html('b')->headers);
        $json = Response::json(null);
        $copy = $json->withAddedHeaders(['X-Tag' => ['a', 'b'], 123 => 'first'])
            ->withAddedHeaders(new Headers(['x-tag' => 'c', 123 => 'second']))
        ;
        Assert::same($copy->headers->all('content-type'), ['application/json']);
        Assert::same($copy->headers->all('x-tag'), ['a', 'b', 'c']);
        Assert::same($copy->headers->all('123'), ['first', 'second']);
        Assert::false($json->headers->has('x-tag'));
        Assert::same($json->headers, Response::json(1)->headers);
    }

    public function keepingResponseMetadataReleasesTheTransferredString(): void
    {
        $size = 8 * 1024 * 1024;
        $response = new Response(body: str_repeat('x', $size));
        $body = $response->takeBody();
        $before = memory_get_usage();
        unset($body);

        Assert::true($before - memory_get_usage() >= $size);
        Assert::same($response->status, 200);
    }

    public function outgoingCopiesShareTheBodyAndReplaceTrailersWithIt(): void
    {
        $trailers = new Headers(['x-count' => '1']);
        $body = new BodyReader\Bytes('payload', $trailers);
        $original = new Response(body: $body);
        $copy = $original->withAddedHeader('set-cookie', 'a=1')->withAddedHeader('set-cookie', 'b=2')->withStatus(201);
        $taken = $copy->takeBody();
        Assert::same($taken, $body);
        Assert::same($taken->trailers(), $trailers);
        Assert::same($copy->headers->all('set-cookie'), ['a=1', 'b=2']);
        Assert::same($copy->status, Status::CREATED);
        Assert::same($original->status, Status::OK);
        $replacement = $copy->withBody('new')->takeBody();
        Assert::same(collectBody($replacement), 'new');
        Assert::same($replacement->trailers(), EMPTY_HEADERS);

        Expect::exception(\LogicException::class);
        $original->takeBody();
    }

    public function serverRequestReadsJsonAndHandsOffItsBodyOnce(): void
    {
        $request = new Request('POST', '/items?id=42', body: '{"id":42}');
        Assert::false(new \ReflectionClass($request)->isCloneable());
        Assert::same($request->body->readJson(), ['id' => 42]);

        Expect::exception(\LogicException::class);
        $request->body->getIterator();
    }

    public function iteratingTheBodyUsesTheDefaultChunkSizeAndClaimsItOnce(): void
    {
        $first = str_repeat('a', 8192);
        $body = new Request('POST', '/', body: $first . 'b')->body;
        $chunks = [];

        foreach ($body as $chunk) {
            $chunks[] = $chunk;
        }

        Assert::same($chunks, [$first, 'b']);
        Expect::exception(\LogicException::class);
        $body->drain();
    }

    public function drainingReadsThroughTheFinalTrailers(): void
    {
        $fields = new Headers(['x-end' => 'yes']);
        $chunks = static function () use ($fields) {
            yield 'first';
            yield 'second';

            return $fields;
        };
        $source = new Chunks($chunks);
        $body = new Request('POST', '/', body: $source)->body;
        $body->drain();

        Assert::same($body->trailers(), $fields);
        Assert::instanceOf(thrown(static fn() => $source->read(1)), StreamClosed::class);
    }

    public function readingAboveTheLimitClosesTheOwnedBody(): void
    {
        $source = new Chunks(['ab', 'cd']);
        $body = new Request('POST', '/', body: $source)->body;
        Assert::instanceOf(thrown(static fn() => $body->readBytes(1)), \OverflowException::class);
        Assert::instanceOf(thrown(static fn() => $source->read(1)), StreamClosed::class);
    }

    public function drainingKeepsTrailersAfterClosingTheReader(): void
    {
        $limits = [];
        $reader = new CallbackReader(static function (int $max) use (&$limits) {
            $limits[] = $max;

            return \count($limits) === 1 ? 'x' : null;
        });
        $fields = new Headers(['x-end' => 'yes']);
        $source = new StubBodyReader($reader, size: null, fields: $fields);
        $body = new Request('POST', '/', body: $source)->body;

        $body->drain();

        Assert::same($limits, [8192, 8192]);
        Assert::true($source->isClosed);
        Assert::same($body->trailers(), $fields);
    }

    public function drainingClosesTheReaderWhenItFails(): void
    {
        $error = new ReadFailed('The request body failed.');
        $source = new StubBodyReader(new CallbackReader(static fn() => throw $error), size: null);
        $body = new Request('POST', '/', body: $source)->body;

        Assert::same(thrown($body->drain(...)), $error);
        Assert::true($source->isClosed);
    }

    public function abandoningARequestIteratorClosesItsSource(): void
    {
        $source = new Chunks(['ab', 'cd']);
        $body = new Request('POST', '/', body: $source)->body;

        foreach ($body as $chunk) {
            Assert::same($chunk, 'ab');
            break;
        }
        Assert::instanceOf(thrown(static fn() => $source->read(1)), StreamClosed::class);
    }

    public function malformedJsonLeavesTheRequestBodyClaimed(): void
    {
        $request = new Request('POST', '/', body: '{');
        Assert::instanceOf(thrown($request->body->readJson(...)), \JsonException::class);
        Assert::true($request->body->isClaimed);
        Expect::exception(\LogicException::class);
        $request->echo();
    }

    public function drainingAnEmptyBodyClaimsIt(): void
    {
        $body = new Request('GET', '/')->body;
        Assert::false($body->isClaimed);
        $body->drain();
        Assert::true($body->isClaimed);

        Expect::exception(\LogicException::class);
        $body->readBytes();
    }

    public function openingChunksClaimsTheBodyBeforeIteration(): void
    {
        $request = new Request('POST', '/', body: 'abc');
        $body = $request->body;
        Assert::same($body, $request->body);
        Assert::false(new \ReflectionClass($body)->isCloneable());
        $chunks = $body->getIterator(2);
        Assert::true($body->isClaimed);
        Assert::instanceOf(thrown($request->echo(...)), \LogicException::class);
        Assert::instanceOf(thrown($request->body->readBytes(...)), \LogicException::class);
        Assert::same(iterator_to_array($chunks), ['ab', 'c']);
    }

    public function droppingAnUnstartedIteratorClosesTheReaderAndKeepsTheBodyClaimed(): void
    {
        $source = new StubBodyReader(new Reader\Bytes('abc'), 3);
        $request = new Request('POST', '/', body: $source);
        $chunks = $request->body->getIterator();
        Assert::false($source->isClosed);
        unset($chunks);

        Assert::true($source->isClosed);
        Expect::exception(\LogicException::class);
        $request->body->readBytes();
    }

    public function takingTheRequestReaderTransfersItsTrailers(): void
    {
        $fields = new Headers(['x-end' => 'yes']);
        $request = new Request('POST', '/', body: new BodyReader\Bytes('abc', $fields));
        $reader = $request->body->takeReader();

        Assert::true($request->body->isClaimed);
        Assert::instanceOf(thrown($request->body->takeReader(...)), \LogicException::class);
        Assert::instanceOf(thrown($request->echo(...)), \LogicException::class);
        Assert::same($reader->read(1), 'a');
        Assert::same(collectBody($reader), 'bc');
        Assert::same($reader->trailers(), $fields);
        Assert::instanceOf(thrown($request->body->trailers(...)), \LogicException::class);
        $reader->close();
    }

    public function echoTransfersTheReaderOnce(): void
    {
        $source = new StubBodyReader(new Reader\Bytes('abc'), 3);
        $request = new Request('POST', '/', body: $source);
        $response = $request->echo();
        Assert::true($request->body->isClaimed);
        Assert::instanceOf(thrown($request->echo(...)), \LogicException::class);
        Assert::instanceOf(thrown($request->body->readBytes(...)), \LogicException::class);
        Assert::instanceOf(thrown($request->body->trailers(...)), \LogicException::class);
        unset($request);

        Assert::false($source->isClosed);
        Assert::same($response->takeBody(), $source);
        Assert::same(collectBody($source), 'abc');
        $source->close();
    }

    public function discardingARequestClosesAnUnclaimedBody(): void
    {
        $source = new Chunks(['abc']);
        $request = new Request('POST', '/', body: $source);
        unset($request);

        Expect::exception(StreamClosed::class);
        $source->read(1);
    }

    public function requestDecodesUrlEncodedFieldsOnce(): void
    {
        $request = new Request('POST', '/?id=query', body: 'id=old&id=new&tag[]=a+b&tag[]=%2B%26');
        Assert::same($request->body->readUrlEncodedForm(), ['id' => 'new', 'tag' => ['a b', '+&']]);
        Assert::same($request->query, ['id' => 'query']);
        Assert::instanceOf(thrown($request->body->getIterator(...)), \LogicException::class);
    }

    public function formRejectsPayloadAboveByteLimit(): void
    {
        $request = new Request('POST', '/', body: 'x=1');
        Assert::instanceOf(thrown(static fn() => $request->body->readUrlEncodedForm(limit: 2)), \OverflowException::class);
        Assert::instanceOf(thrown($request->body->getIterator(...)), \LogicException::class);
    }

    public function formRejectsFieldsAbovePhpInputLimit(): void
    {
        $bytes = str_repeat('x=1&', (int) \ini_get('max_input_vars')) . 'last=2';
        $request = new Request('POST', '/', body: $bytes);
        Assert::instanceOf(thrown(static fn() => @$request->body->readUrlEncodedForm()), \OverflowException::class);
        Assert::instanceOf(thrown($request->body->getIterator(...)), \LogicException::class);
    }

    public function formRejectsExcessNestingWithErrorDisplayEnabled(): void
    {
        $display = ini_set('display_errors', '1');
        \assert($display !== false);

        try {
            $depth = (int) \ini_get('max_input_nesting_level');
            $name = 'x' . str_repeat('%5Bk%5D', $depth);
            $valid = new Request('POST', '/', body: $name . '=1');
            Assert::true(isset($valid->body->readUrlEncodedForm()['x']));
            Assert::same(\ini_get('display_errors'), '1');

            $request = new Request('POST', '/', body: 'ok=1&' . $name . '%5Bk%5D=2');
            Assert::instanceOf(thrown($request->body->readUrlEncodedForm(...)), \OverflowException::class);
            Assert::same(\ini_get('display_errors'), '1');

            $ignored = '..Host-item' . str_repeat('[k]', $depth + 1);
            $request = new Request('POST', '/', body: 'ok=1&' . $ignored . '=2');
            Assert::same($request->body->readUrlEncodedForm(), ['ok' => '1']);
        } finally {
            ini_set('display_errors', $display);
        }
    }

    public function messagesShareTheEmptyReaderAndHandItOffSeparately(): void
    {
        $request = new Request('POST', '/', body: '');
        Assert::same($request->body, $request->body);
        Assert::same($request->body->takeReader(), EMPTY_BODY);
        Assert::instanceOf(thrown($request->body->readBytes(...)), \LogicException::class);
        Assert::same(new Request('GET', '/')->body->readBytes(), '');
        $response = new Response();
        $copy = $response->withHeader('accept', '*/*');
        Assert::same($copy->takeBody(), EMPTY_BODY);
        EMPTY_BODY->close();
        Assert::same(new Response()->takeBody(), EMPTY_BODY);
        Assert::same($response->withBody('')->takeBody(), EMPTY_BODY);

        Expect::exception(\LogicException::class);
        $response->takeBody();
    }

    public function exposesTrailersOnTheRequestAfterTheReaderEnds(): void
    {
        $buffer = new Buffer(bytes: "3\r\nabc\r\n0\r\nX-End: yes\r\n\r\nnext");
        $body = new ChunkedReader($buffer, new Reader\Bytes(''));
        $request = new Request('POST', new Uri('/'), body: $body);

        Assert::instanceOf(thrown($request->body->trailers(...)), \LogicException::class);
        Assert::false($request->body->isClaimed);
        Assert::false($body->isComplete);
        Assert::same(iterator_to_array($request->body->getIterator(1)), ['a', 'b', 'c']);
        Assert::true($body->isComplete);
        $trailers = $request->body->trailers();
        Assert::same($trailers->get('x-end'), 'yes');
        Assert::same($request->body->trailers(), $trailers);
        Assert::same($buffer->drain(), 'next');
    }
}
