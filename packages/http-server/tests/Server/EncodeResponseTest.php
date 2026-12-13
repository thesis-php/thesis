<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;
use Thesis\Dispatcher;
use Thesis\Http\Body\InMemory;
use Thesis\Http\ContentCoding\Gzip;
use Thesis\Http\Server\ErrorHandler\HtmlErrorHandler;
use Thesis\Http\Server\Middleware\EncodeResponse;
use Thesis\Http\Server\Middleware\Pipeline;
use Thesis\Http\Server\Stub\PrefixCoding;
use Thesis\Http\Server\Stub\PrefixedBodyReader;
use Thesis\Http\Status;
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
    #[DataSet(['gzip; Q=0.4, identity;q=0.4', true])]
    #[DataSet(['gzip;q=0.8, x-gzip;q=0, identity;q=0.5', true])]
    #[DataSet(['gzip;q=1;other=1', false])]
    #[DataSet(['gzip;xq=1', false])]
    #[DataSet(['br', false])]
    #[DataSet(['', false])]
    public function negotiates(string $field, bool $compressed): void
    {
        $request = new Request('GET', '/', ['accept-encoding' => $field]);
        $response = Pipeline::wrap(static fn() => new Response(
            headers: ['vary' => 'Origin', 'content-length' => '7'],
            body: 'payload',
        ), [new EncodeResponse([new Gzip()])])($request, $this->context);
        Assert::same('Origin, Accept-Encoding', $response->headers->get('vary'));
        Assert::same($compressed ? 'gzip' : null, $response->headers->get('content-encoding'));
        Assert::same($compressed ? null : '7', $response->headers->get('content-length'));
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

    /**
     * @param StatusCode $status
     */
    #[DataSet([200, 'bytes=0-0'], 'range with a successful response')]
    #[DataSet([412, null], 'precondition failure without a range')]
    public function preservesOtherPreEncodedResponses(int $status, ?string $range): void
    {
        $headers = ['Accept-Encoding' => '*;q=0'];

        if ($range !== null) {
            $headers['Range'] = $range;
        }
        $request = new Request('GET', '/', $headers);
        $original = new Response($status, ['accept-ranges' => 'bytes', 'content-encoding' => 'gzip']);
        $handle = Pipeline::wrap(static fn() => $original, [new EncodeResponse([new Gzip()])]);

        Assert::same($handle($request, $this->context), $original);
    }

    public function preservesVaryWhenEncodingWeakensAnIfMatchValidator(): void
    {
        $request = new Request('GET', '/', ['accept-encoding' => 'gzip', 'if-match' => '"version"']);
        $original = new Response(headers: ['etag' => '"version"', 'vary' => 'Origin']);
        $handle = Pipeline::wrap(static fn() => $original, [new EncodeResponse([new Gzip()])]);

        $response = $handle($request, $this->context);

        Assert::same($response->status, Status::PRECONDITION_FAILED);
        Assert::same($response->headers->get('vary'), 'Origin, Accept-Encoding');
    }

    /**
     * @param non-empty-string $method
     * @param StatusCode $status
     */
    #[DataSet(['GET', 200, 'bytes=0-1', true, 406])]
    #[DataSet(['GET', 200, 'bytes=0-1', false, 200])]
    #[DataSet(['GET', 200, 'bytes-other=0-1', true, 200])]
    #[DataSet(['POST', 200, 'bytes=0-1', true, 200])]
    #[DataSet(['CONNECT', 300, 'bytes=0-1', true, 300])]
    public function requiresIdentityOnlyForASupportedGetRange(string $method, int $status, string $range, bool $supports, int $expected): void
    {
        $request = new Request($method, '/', ['Range' => $range, 'Accept-Encoding' => 'gzip, identity;q=0']);
        $headers = $supports ? ['Accept-Ranges' => 'bytes'] : [];
        $pipeline = Pipeline::wrap(static fn() => new Response($status, $headers, 'part'), [new EncodeResponse([new Gzip()])]);
        $response = $pipeline($request, $this->context);
        Assert::same($response->status, $expected);
        Assert::same($response->headers->get('content-encoding'), $expected === 406 ? null : 'gzip');
    }

    public function continuesAfterAShortStreamingRead(): void
    {
        $request = new Request('GET', '/', ['accept-encoding' => 'gzip']);
        $response = Pipeline::wrap(static fn() => new Response(
            body: new PrefixedBodyReader(new InMemory('tail')),
        ), [new EncodeResponse([new Gzip()])])($request, $this->context);

        Assert::same('!tail', gzdecode(collectBody($response->takeBody())));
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
