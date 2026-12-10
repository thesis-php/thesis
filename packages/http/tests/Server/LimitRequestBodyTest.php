<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Test;
use Thesis\Dispatcher;
use Thesis\Http\Body\IterableBody;
use Thesis\Http\ContentCoding\DecodingFailed;
use Thesis\Http\Headers;
use Thesis\Http\Server\ErrorHandler\HtmlErrorHandler;
use Thesis\Http\Server\Middleware\LimitRequestBody;
use Thesis\Http\Server\Middleware\Pipeline;
use function Thesis\Http\thrown;

#[Test]
final readonly class LimitRequestBodyTest
{
    private Context $context;

    public function __construct()
    {
        $this->context = new Context(new HtmlErrorHandler(), new Dispatcher());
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
        $response = $handler(new Request('POST', '/', body: $exact), $this->context);
        Assert::same($response->headers->get('x-end'), 'yes');

        $large = new IterableBody(['ab', 'cd']);
        $error = thrown(fn() => $handler(new Request('POST', '/', body: $large), $this->context));
        Assert::instanceOf($error, DecodingFailed::class);
        Assert::same($error->status, 413);
    }

    public function freezesTheStrictestLimitWhenHandingOffTheBody(): void
    {
        foreach ([[3, 5], [5, 3]] as [$first, $second]) {
            $request = new Request('POST', '/', body: new IterableBody(['abcd']));
            $request->limitBodySize($first);
            $request->limitBodySize($second);
            $body = $request->takeBody();
            Assert::instanceOf(thrown(static fn() => $request->takeBody()), \LogicException::class);
            Assert::instanceOf(thrown(static fn() => $request->limitBodySize(1)), \LogicException::class);
            Assert::instanceOf(thrown(static fn() => $request->requireBodyRate(100)), \LogicException::class);
            Assert::instanceOf(thrown($body->discard(...)), DecodingFailed::class);
        }
    }
}
