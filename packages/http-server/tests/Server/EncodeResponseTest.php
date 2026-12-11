<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Dispatcher;
use Thesis\Http\Body\InMemory;
use Thesis\Http\ContentCoding\Gzip;
use Thesis\Http\Internal\Http1\FixedLengthReader;
use Thesis\Http\Server\ErrorHandler\HtmlErrorHandler;
use Thesis\Http\Server\Internal\Http1\ScriptedReader;
use Thesis\Http\Server\Middleware\EncodeResponse;
use Thesis\Http\Server\Middleware\Pipeline;
use Thesis\Http\Server\Stub\PrefixCoding;
use Thesis\Http\Server\Stub\PrefixedBodyReader;
use Thesis\Http\Status;
use Thesis\Io\Buffer;
use Thesis\Io\StreamClosed;
use function Thesis\Http\Internal\collectBody;

/**
 * @phpstan-import-type StatusCode from Status
 */
#[Test]
final readonly class EncodeResponseTest
{
    private Context $context;

    public function __construct()
    {
        $this->context = new Context(new HtmlErrorHandler(), new Dispatcher());
    }

    #[DataSet(['X-PREFIX', 'prefix'])]
    #[DataSet(['X-GZIP', 'gzip'])]
    #[DataSet(['x-prefix;q=0, *;q=1', 'gzip'])]
    #[DataSet(['gzip;q=0.2, prefix', 'prefix'])]
    #[DataSet(['gzip, prefix', 'prefix'])]
    #[DataSet(['prefix;q=0, *;q=1', 'gzip'])]
    public function selectsOneConfiguredEncoder(string $accept, string $expected): void
    {
        $request = new Request('GET', '/', ['accept-encoding' => $accept]);
        $middleware = new EncodeResponse([new PrefixCoding(), new Gzip()]);
        $response = Pipeline::wrap(static fn() => new Response(body: 'body'), [$middleware])($request, $this->context);

        Assert::same($response->headers->get('content-encoding'), $expected);
        $bytes = collectBody($response->takeBody());
        Assert::same($expected === 'gzip' ? gzdecode($bytes) : $bytes, $expected === 'gzip' ? 'body' : '!body');
    }

    public function refusesExcludedRepresentations(): void
    {
        $request = new Request('GET', '/', ['accept-encoding' => '*;q=0']);
        $middleware = new EncodeResponse([new Gzip()]);
        $response = Pipeline::wrap(static fn() => new Response(body: 'payload'), [$middleware])($request, $this->context);
        Assert::same(Status::NOT_ACCEPTABLE, $response->status);
        Assert::same('Accept-Encoding', $response->headers->get('vary'));
    }

    #[DataSet(['gzip, br', true])]
    #[DataSet(['GZip;q=0.125', true])]
    #[DataSet(['*;q=0.8', true])]
    #[DataSet(['*;q=1, gzip;q=0', false])]
    #[DataSet(['gzip;q=0.3, identity;q=0.7', false])]
    #[DataSet(['gzip;q=1.5', false])]
    #[DataSet(['br', false])]
    #[DataSet(['', false])]
    public function negotiates(string $field, bool $compressed): void
    {
        $request = new Request('GET', '/', ['accept-encoding' => $field]);
        $payload = str_repeat('payload', 3000);
        $response = Pipeline::wrap(static fn() => new Response(
            headers: ['vary' => 'Origin', 'content-length' => (string) \strlen($payload)],
            body: new InMemory($payload, ['x-end' => 'yes', 'repr-digest' => 'original']),
        ), [new EncodeResponse([new Gzip()])])($request, $this->context);
        Assert::same('Origin, Accept-Encoding', $response->headers->get('vary'));
        Assert::same($compressed ? 'gzip' : null, $response->headers->get('content-encoding'));
        Assert::same($compressed ? null : (string) \strlen($payload), $response->headers->get('content-length'));
        $body = $response->takeBody();
        $data = '';

        while (($bytes = $body->read(7)) !== null) {
            $data .= $bytes;
        }
        Assert::same($payload, $compressed ? gzdecode($data) : $data);
        Assert::same($compressed ? null : 'original', $body->trailers()->get('repr-digest'));
        Assert::same('yes', $body->trailers()->get('x-end'));
    }

    /**
     * @param non-empty-string $method
     * @param StatusCode $status
     */
    #[DataSet(['HEAD', Status::OK])]
    #[DataSet(['GET', Status::NOT_MODIFIED])]
    public function negotiatesRepresentationMetadata(string $method, int $status): void
    {
        $request = new Request($method, '/', ['accept-encoding' => 'gzip']);
        $response = Pipeline::wrap(static fn() => new Response(
            status: $status,
            headers: ['content-length' => '99', 'etag' => '"v1"', 'vary' => 'Origin, ACCEPT-Encoding'],
        ), [new EncodeResponse([new Gzip()])])($request, $this->context);
        Assert::same('Origin, ACCEPT-Encoding', $response->headers->get('vary'));
        Assert::same('gzip', $response->headers->get('content-encoding'));
        Assert::same(null, $response->headers->get('content-length'));
        Assert::same('W/"v1"', $response->headers->get('etag'));
        Assert::same('', collectBody($response->takeBody()));
    }

    public function preservesRangeBytesAndVariesOnEncoding(): void
    {
        $request = new Request('GET', '/', ['accept-encoding' => 'gzip']);
        $response = Pipeline::wrap(static fn() => new Response(
            status: Status::PARTIAL_CONTENT,
            body: 'part',
        ), [new EncodeResponse([new Gzip()])])($request, $this->context);
        Assert::same('Accept-Encoding', $response->headers->get('vary'));
        Assert::same(null, $response->headers->get('content-encoding'));
        Assert::same('part', collectBody($response->takeBody()));
    }

    public function refusesAnUnacceptableRangeEvenWithAnEncodedErrorPage(): void
    {
        $request = new Request('GET', '/', ['range' => 'bytes=0-0', 'accept-encoding' => 'gzip, identity;q=0']);
        $response = Pipeline::wrap(static fn() => new Response(
            status: Status::PRECONDITION_FAILED,
            headers: ['accept-ranges' => 'bytes', 'content-encoding' => 'gzip', 'vary' => 'Origin'],
        ), [new EncodeResponse([new Gzip()])])($request, $this->context);

        Assert::same($response->status, Status::NOT_ACCEPTABLE);
        Assert::same($response->headers->get('vary'), 'Origin, Range, Accept-Encoding');
        Assert::null($response->headers->get('content-encoding'));
    }

    public function continuesAfterAShortStreamingRead(): void
    {
        $request = new Request('GET', '/', ['accept-encoding' => 'gzip']);
        $response = Pipeline::wrap(static fn() => new Response(
            body: new PrefixedBodyReader(new InMemory('tail')),
        ), [new EncodeResponse([new Gzip()])])($request, $this->context);

        Assert::same('!tail', gzdecode(collectBody($response->takeBody())));
    }

    public function closingDuringTheFirstReadStopsCompression(): void
    {
        $source = new ScriptedReader('a');
        $source->beforeRead = static function () {
            \Fiber::suspend();
        };
        $body = new Gzip()->encode(new FixedLengthReader(new Buffer(), $source, size: 1));
        $reading = new \Fiber(static fn() => $body->read(1));
        $reading->start();

        $body->close();
        Expect::exception(StreamClosed::class);
        $reading->resume();
    }

    public function compressesAnEmptyRepresentation(): void
    {
        $request = new Request('GET', '/', ['accept-encoding' => 'gzip, identity;q=0']);
        $middleware = new EncodeResponse([new Gzip()]);
        $next = static fn() => new Response(headers: ['vary' => '*']);
        $response = Pipeline::wrap($next, [$middleware])($request, $this->context);
        Assert::same('*', $response->headers->get('vary'));
        $body = $response->takeBody();
        Assert::same('', gzdecode(collectBody($body)));
        Assert::null($body->read(1));
    }

    /**
     * @param non-empty-string $method
     * @param StatusCode $status
     * @param array<non-empty-string, string> $headers
     */
    #[DataSet(['GET', Status::EARLY_HINTS, []])]
    #[DataSet(['GET', Status::NO_CONTENT, []])]
    #[DataSet(['GET', Status::RESET_CONTENT, []])]
    #[DataSet(['CONNECT', Status::OK, []])]
    #[DataSet(['GET', Status::OK, ['content-encoding' => 'br']])]
    public function preservesMetadata(string $method, int $status, array $headers): void
    {
        $request = new Request($method, '/', ['accept-encoding' => 'gzip']);
        $middleware = new EncodeResponse([new Gzip()]);
        $response = Pipeline::wrap(static fn() => new Response($status, $headers), [$middleware])($request, $this->context);
        Assert::same($headers['vary'] ?? null, $response->headers->get('vary'));
        Assert::same($headers['content-length'] ?? null, $response->headers->get('content-length'));
        Assert::same($headers['content-encoding'] ?? null, $response->headers->get('content-encoding'));
        Assert::same('', collectBody($response->takeBody()));
    }
}
