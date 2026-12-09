<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Test;
use Thesis\Dispatcher;
use Thesis\Http\Body\IterableBody;
use Thesis\Http\ContentCoding\Gzip;
use Thesis\Http\Headers;
use Thesis\Http\Server\ErrorHandler\HtmlErrorHandler;
use Thesis\Http\Server\Middleware\DecodeRequest;
use Thesis\Http\Server\Middleware\LimitRequestBody;
use Thesis\Http\Server\Middleware\Pipeline;

#[Test]
final readonly class LimitRequestBodyTest
{
    private Context $context;

    public function __construct()
    {
        $this->context = new Context(new HtmlErrorHandler(), new Dispatcher());
    }

    public function refusesKnownOversizeBeforeCallingTheHandler(): void
    {
        $handler = Pipeline::wrap(static fn() => new Response(204), [new LimitRequestBody(3)]);
        Assert::same($handler(new Request('test', 'POST', '/', body: 'abcd'), $this->context)->status, 413);
        Assert::same($handler(new Request('test', 'POST', '/', body: 'abc'), $this->context)->status, 204);
    }

    public function countsBothReadAndDiscardAndPreservesTrailersAtTheLimit(): void
    {
        $handler = Pipeline::wrap(static function (Request $request) {
            $body = $request->takeBody();
            Assert::same($body->read(1), 'a');

            return new Response(headers: $body->discard());
        }, [new LimitRequestBody(3)]);
        $exact = new IterableBody(static function () {
            yield 'ab';
            yield 'c';

            return new Headers(['x-end' => 'yes']);
        });
        $response = $handler(new Request('test', 'POST', '/', body: $exact), $this->context);
        Assert::same($response->headers->get('x-end'), 'yes');

        $large = new IterableBody(['ab', 'cd']);
        Assert::same($handler(new Request('test', 'POST', '/', body: $large), $this->context)->status, 413);
    }

    public function limitsTheDecodedJsonPayload(): void
    {
        $handler = Pipeline::wrap(static function (Request $request) {
            $request->takeJson();

            return new Response(204);
        }, [new DecodeRequest([new Gzip()]), new LimitRequestBody(3)]);

        foreach (['[1]' => 204, '[12]' => 413] as $json => $status) {
            $bytes = gzencode($json);
            \assert($bytes !== false);
            $request = new Request('test', 'POST', '/', ['content-encoding' => 'gzip'], $bytes);
            Assert::same($handler($request, $this->context)->status, $status);
        }
    }
}
