<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Dispatcher;
use Thesis\Http\Server\ErrorHandler\HtmlErrorHandler;
use Thesis\Http\Server\Middleware\Pipeline;
use Thesis\Http\Server\Stub\CallbackMiddleware;
use function Thesis\Http\getRequest;

#[Test]
final readonly class PipelineTest
{
    private Context $context;

    public function __construct()
    {
        $this->context = new Context(new HtmlErrorHandler(), new Dispatcher());
    }

    public function emptyMiddlewareReturnsTheOriginalHandler(): void
    {
        $handler = static fn() => new Response();

        Assert::same($handler, Pipeline::wrap($handler, []));
        Assert::same($handler, Pipeline::wrap($handler, new \EmptyIterator()));
    }

    public function wrapsInOrderAndBindsEachRequest(): void
    {
        $context = $this->context;
        $request = getRequest('/');
        $calls = [];
        $outer = new CallbackMiddleware(static function (Request $incoming, Context $connection, callable $next) use (&$calls) {
            $calls[] = [$incoming, $connection];

            return $next();
        });
        $inner = new CallbackMiddleware(static function (Request $incoming, Context $connection, callable $next) use (&$calls) {
            $calls[] = $connection;

            return $incoming->uri->getRawPath() === '/' ? $next() : $connection->errorHandler->handleError(403, $incoming);
        });
        $endpoint = static function (Request $incoming, Context $connection) use (&$calls) {
            $calls[] = [$incoming, $connection];

            return new Response(201);
        };
        $middleware = static function () use ($outer, $inner) {
            yield 'layer' => $outer;
            yield 'layer' => $inner;
        };
        $handler = Pipeline::wrap($endpoint, $middleware());

        Assert::same(201, $handler($request, $this->context)->status);
        $denied = getRequest('/private');
        Assert::same(403, $handler($denied, $this->context)->status);
        Assert::same([[$request, $context], $context, [$request, $context], [$denied, $context], $context], $calls);
    }

    public function distinguishesBindingsFromTheKeyDefault(): void
    {
        /** @var ContextKey<string|null> */
        $key = new ContextKey('guest');
        Assert::false($this->context->has($key));
        Assert::same($this->context->get($key), 'guest');

        $guest = $this->context->with($key, 'guest');
        Assert::true($guest->has($key));
        Assert::same($guest->get($key), 'guest');

        $anonymous = $guest->with($key, null);
        Assert::true($anonymous->has($key));
        Assert::null($anonymous->get($key));
        Assert::same($guest->get($key), 'guest');
    }

    public function passesBindingsOnlyToTheSelectedInvocation(): void
    {
        /** @var ContextKey<string|null> */
        $user = new ContextKey(null);
        $seen = [];
        $outer = new CallbackMiddleware(static function ($request, $context, $next) use ($user) {
            $next($context->with($user, 'alice'));

            return $next();
        });
        $inner = new CallbackMiddleware(static function ($request, $context, $next) use ($user, &$seen) {
            $seen[] = $context->get($user);

            return $next($context->with($user, 'bob'));
        });
        $endpoint = static function (Request $request, Context $context) use ($user, &$seen) {
            $seen[] = $context->get($user);

            return new Response();
        };
        $handler = Pipeline::wrap($endpoint, [$outer, $inner]);

        $handler(getRequest('/'), $this->context);
        Assert::same($seen, ['alice', 'bob', null, 'bob']);
        Assert::null($this->context->get($user));
    }

    public function rejectsReentryWhileTheInnerLayerIsRunning(): void
    {
        $endpoint = static fn() => new Response();
        $saved = $endpoint;
        $outer = new CallbackMiddleware(static function (Request $_, Context $context, callable $next) use (&$saved) {
            $saved = $next;

            return $next();
        });
        $inner = new CallbackMiddleware(static function () use (&$saved) {
            return $saved();
        });
        $handler = Pipeline::wrap($endpoint, [$outer, $inner]);

        Expect::exception(\LogicException::class);
        $handler(getRequest('/'), $this->context);
    }

    #[DataSet([false], 'middleware returns')]
    #[DataSet([true], 'middleware throws')]
    public function expiresTheInnerContinuationWhileTheOuterMiddlewareStillRuns(bool $throws): void
    {
        $endpoint = static fn() => new Response();
        $saved = $endpoint;
        $outer = new CallbackMiddleware(static function (Request $_, Context $context, callable $next) use (&$saved) {
            try {
                $next();
            } finally {
                $saved();
            }

            return new Response();
        });
        $inner = new CallbackMiddleware(static function (Request $_, Context $context, callable $next) use (&$saved, $throws) {
            $saved = $next;

            return $throws ? throw new \RuntimeException('Middleware failed.') : new Response();
        });
        $handler = Pipeline::wrap($endpoint, [$outer, $inner]);

        Expect::exception(\LogicException::class)->withMessage('The middleware invocation has ended.');
        $handler(getRequest('/'), $this->context);
    }

    public function repeatsTheSameInnerLayerAfterItReturns(): void
    {
        $twice = new CallbackMiddleware(static function (Request $_, Context $context, callable $next) {
            $next();

            return $next();
        });
        $deny = new CallbackMiddleware(static fn() => new Response(403));
        $handler = Pipeline::wrap(static fn() => new Response(), [$twice, $deny]);

        $response = $handler(getRequest('/'), $this->context);
        Assert::same(403, $response->status);
    }

    public function retriesAfterTheHandlerThrows(): void
    {
        $request = getRequest('/');
        $attempts = [];
        $retry = new CallbackMiddleware(static function (Request $_, Context $context, callable $next) {
            try {
                return $next();
            } catch (\RuntimeException) {
                return $next();
            }
        });
        $endpoint = static function (Request $incoming, Context $connection) use (&$attempts) {
            $attempts[] = [$incoming, $connection];

            if (\count($attempts) === 1) {
                throw new \RuntimeException('Try again.');
            }

            return new Response(201);
        };
        $handler = Pipeline::wrap($endpoint, [$retry]);

        Assert::same(201, $handler($request, $this->context)->status);
        Assert::same([[$request, $this->context], [$request, $this->context]], $attempts);
    }
}
