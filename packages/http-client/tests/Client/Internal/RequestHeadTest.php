<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Internal;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;
use Thesis\Http\BodyReader;
use Thesis\Http\Client\Request;

#[Test]
final class RequestHeadTest
{
    public function rejectsAPortAboveTheTcpRange(): void
    {
        $request = new Request('GET', 'http://example.test:65536/');
        Expect::exception(\ValueError::class)->withMessage('A request port must be at most 65535, got 65536.');
        RequestHead::of($request, $request->takeBody());
    }

    public function rejectsCallerSuppliedFraming(): void
    {
        $request = new Request('GET', 'http://example.test', ['Content-Length' => '7']);
        Expect::exception(\ValueError::class)->withMessage('The header "content-length" belongs to an HTTP/1.1 connection and is written by the codec.');
        RequestHead::of($request, $request->takeBody());
    }

    #[DataProvider('requests')]
    public function writesTheTargetAuthorityAndFraming(Request $request, string $expected): void
    {
        Assert::same(RequestHead::of($request, $request->takeBody())->toString(), $expected . "\r\n\r\n");
    }

    /**
     * @return iterable<string, array{Request, string}>
     */
    public static function requests(): iterable
    {
        foreach (['POST', 'PUT', 'PATCH'] as $method) {
            yield $method => [
                new Request($method, 'http://example.test'),
                "{$method} / HTTP/1.1\r\nHost: example.test\r\nContent-Length: 0",
            ];
        }
        yield 'asterisk' => [new Request('OPTIONS', 'http://example.test'), "OPTIONS * HTTP/1.1\r\nHost: example.test"];
        yield 'empty query' => [new Request('OPTIONS', 'http://example.test?'), "OPTIONS /? HTTP/1.1\r\nHost: example.test"];
        yield 'explicit path' => [new Request('OPTIONS', 'http://example.test/'), "OPTIONS / HTTP/1.1\r\nHost: example.test"];
        yield 'authority and raw target' => [
            new Request('GET', 'http://user@example.test:65535/a%2Fb?x=%2F#local', body: 'a'),
            "GET /a%2Fb?x=%2F HTTP/1.1\r\nHost: example.test:65535\r\nContent-Length: 1",
        ];
        yield 'known size with trailers' => [
            new Request('PUT', 'http://example.test/', body: new BodyReader\Bytes('ab', ['x-end' => 'yes'])),
            "PUT / HTTP/1.1\r\nHost: example.test\r\nTransfer-Encoding: chunked",
        ];
    }
}
