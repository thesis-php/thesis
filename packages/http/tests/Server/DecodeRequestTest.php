<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;
use Thesis\Dispatcher;
use Thesis\Http\Body\IterableBody;
use Thesis\Http\Body\StringBody;
use Thesis\Http\ContentCoding\Deflate;
use Thesis\Http\ContentCoding\Gzip;
use Thesis\Http\Headers;
use Thesis\Http\Server\ErrorHandler\HtmlErrorHandler;
use Thesis\Http\Server\Middleware\DecodeRequest;
use Thesis\Http\Server\Middleware\EncodeResponse;
use Thesis\Http\Server\Middleware\Pipeline;

#[Test]
final readonly class DecodeRequestTest
{
    private Context $context;

    public function __construct()
    {
        $this->context = new Context(new HtmlErrorHandler(), new Dispatcher());
    }

    public function decodedStreamHasOneOwner(): void
    {
        $body = new Gzip()->decode(new StringBody(''), maxDecodedBytes: 0);
        Assert::false(new \ReflectionObject($body)->isCloneable());
    }

    public function exchangesDeflateWithZlib(): void
    {
        $payload = str_repeat('some payload', 1000);
        $encoded = gzcompress($payload);
        \assert($encoded !== false);
        $codec = new Deflate();
        $handler = Pipeline::wrap(static fn(Request $decoded) => $decoded->echo(), [
            new EncodeResponse([new Gzip(), $codec]),
            new DecodeRequest([$codec], maxDecodedBytes: \strlen($payload)),
        ]);
        $request = new Request(
            id: 'test',
            method: 'POST',
            uri: '/',
            headers: ['content-encoding' => 'deflate', 'accept-encoding' => 'deflate'],
            body: new IterableBody(str_split($encoded, 3)),
        );

        $response = $handler($request, $this->context);

        Assert::same($response->headers->get('content-encoding'), 'deflate');
        Assert::same(gzuncompress($response->takeBody()->readAll()), $payload);
    }

    public function validatesTheDeflateWrapperAndDecodedLimit(): void
    {
        $encoded = gzcompress('abc');
        $raw = gzdeflate('abc');
        \assert($encoded !== false && $raw !== false);
        $handler = Pipeline::wrap(static function (Request $decoded) {
            $decoded->takeBody()->discard();

            return new Response();
        }, [new DecodeRequest([new Deflate()], maxDecodedBytes: 3)]);

        foreach ([$raw, substr($encoded, 0, -1), $encoded . $encoded, $encoded . 'x'] as $invalid) {
            $request = new Request('test', 'POST', '/', ['content-encoding' => 'deflate'], $invalid);
            Assert::same($handler($request, $this->context)->status, 400);
        }

        $large = gzcompress('abcd');
        \assert($large !== false);
        $request = new Request('test', 'POST', '/', ['content-encoding' => 'deflate'], $large);
        Assert::same($handler($request, $this->context)->status, 413);
    }

    public function removesCodingsInReverseOrder(): void
    {
        $gzip = gzencode('data');
        \assert($gzip !== false);
        $encoded = gzcompress($gzip);
        \assert($encoded !== false);
        $request = new Request('test', 'POST', '/', ['content-encoding' => ['X-GZip', 'deflate']], $encoded);
        $handler = Pipeline::wrap(static fn(Request $decoded) => $decoded->echo(), [
            new DecodeRequest([new Deflate(), new Gzip()]),
        ]);

        Assert::same($handler($request, $this->context)->takeBody()->readAll(), 'data');
    }

    public function rejectsExcessLayersBeforeTakingTheBody(): void
    {
        $request = new Request('test', 'POST', '/', ['content-encoding' => 'gzip, deflate'], 'original');
        $handler = Pipeline::wrap(static fn() => new Response(), [
            new DecodeRequest([new Gzip(), new Deflate()], maxLayers: 1),
        ]);

        $response = $handler($request, $this->context);
        Assert::same($response->status, 415);
        Assert::same($response->headers->get('accept-encoding'), 'gzip, deflate');
        Assert::same($request->takeBody()->readAll(), 'original');
    }

    public function streamsMembersAndNegotiatesTheResponseIndependently(): void
    {
        $first = gzencode('one');
        $last = gzencode('two');
        \assert($first !== false && $last !== false);
        $body = new IterableBody(static function () use ($first, $last) {
            yield $first[0];
            yield substr($first, 1) . $last;

            return new Headers(['x-end' => 'yes', 'content-digest' => 'original']);
        });
        $headers = [
            'content-encoding' => 'GZip',
            'accept-encoding' => 'gzip',
            'content-type' => 'text/plain',
            'content-length' => (string) (\strlen($first) + \strlen($last)),
        ];
        $request = new Request('test', 'POST', '/', $headers, $body);
        $handler = Pipeline::wrap(static function (Request $decoded) {
            Assert::null($decoded->headers->get('content-encoding'));
            Assert::null($decoded->headers->get('content-length'));
            Assert::same($decoded->headers->get('content-type'), 'text/plain');
            $body = $decoded->takeBody();
            $payload = '';

            while (($chunk = $body->read(1)) !== null) {
                Assert::same(\strlen($chunk), 1);
                $payload .= $chunk;
            }

            Assert::same($body->trailers()->get('x-end'), 'yes');
            Assert::null($body->trailers()->get('content-digest'));

            return new Response(body: $payload);
        }, [new EncodeResponse([new Gzip()]), new DecodeRequest([new Gzip()], 6)]);

        $response = $handler($request, $this->context);

        Assert::same($response->headers->get('content-encoding'), 'gzip');
        Assert::same(gzdecode($response->takeBody()->readAll()), 'onetwo');
        Assert::same($request->headers->get('content-encoding'), 'GZip');
    }

    #[DataSet(['br'])]
    #[DataSet(['gzip, br'])]
    public function refusesUnsupportedContentCodings(string $encoding): void
    {
        $request = new Request('test', 'POST', '/', ['content-encoding' => $encoding]);
        $handler = Pipeline::wrap(static fn() => new Response(), [new DecodeRequest([new Gzip()])]);
        $response = $handler($request, $this->context);

        Assert::same($response->status, 415);
        Assert::same($response->headers->get('accept-encoding'), 'gzip');
    }

    public function ignoresEmptyListElementsAroundIdentity(): void
    {
        $request = new Request('test', 'POST', '/', ['content-encoding' => ', IDENTITY,'], 'plain');
        $handler = Pipeline::wrap(static fn(Request $incoming) => $incoming->echo(), [new DecodeRequest([])]);

        Assert::same($handler($request, $this->context)->takeBody()->readAll(), 'plain');
    }

    public function readsPlainRequestsWithoutTakingTheirBody(): void
    {
        $request = new Request('test', 'POST', '/', body: 'plain');
        $handler = Pipeline::wrap(static fn(Request $incoming) => $incoming->echo(), [new DecodeRequest([new Gzip()])]);
        Assert::same($handler($request, $this->context)->takeBody()->readAll(), 'plain');
    }

    public function enforcesTheDecodedLimitAcrossIncrementalReads(): void
    {
        $bytes = gzencode(str_repeat('abc', 100));
        \assert($bytes !== false);
        $handler = Pipeline::wrap(static function (Request $request) {
            $request->takeBody()->discard();

            return new Response();
        }, [new DecodeRequest([new Gzip()], 599)]);
        $request = new Request('test', 'POST', '/', ['content-encoding' => 'gzip'], $bytes . $bytes);
        $response = $handler($request, $this->context);
        Assert::same($response->status, 413);
    }

    public function rejectsCorruptionAndTruncationWhenRead(): void
    {
        $bytes = gzencode('data');
        \assert($bytes !== false);
        $read = Pipeline::wrap(static function (Request $request) {
            $request->takeBody()->readAll();

            return new Response();
        }, [new DecodeRequest([new Gzip()])]);
        $ignore = Pipeline::wrap(static fn() => new Response(204), [new DecodeRequest([new Gzip()])]);

        foreach (['', 'garbage', substr($bytes, 0, -1), $bytes . 'extra'] as $invalid) {
            $request = new Request('test', 'POST', '/', ['content-encoding' => 'gzip'], $invalid);
            Assert::same($ignore($request->withBody($invalid), $this->context)->status, 204);
            Assert::same($read($request, $this->context)->status, 400);
        }
    }
}
