<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Dispatcher;
use Thesis\Http\Server\ErrorHandler\HtmlErrorHandler;
use Thesis\Http\Server\Middleware\Cors;
use Thesis\Http\Server\Middleware\Pipeline;
use Thesis\Http\Server\Router\Route;
use function Thesis\Time\ms;
use const Thesis\Time\ZERO_DURATION;

#[Test]
final readonly class CorsTest
{
    private const string ORIGIN = 'https://app.example';

    private Context $context;

    public function __construct()
    {
        $this->context = new Context(new HtmlErrorHandler(), new Dispatcher());
    }

    public function wrapsRouter(): void
    {
        $cors = new Cors(
            origins: [self::ORIGIN],
            methods: ['PATCH'],
            headers: ['Authorization', 'X-Tag'],
            credentials: true,
            exposeHeaders: ['ETag', 'X-Request-Id'],
            maxAge: ms(1500),
        );
        $handler = Pipeline::wrap(new Router([]), [$cors]);
        $fields = [
            'origin' => self::ORIGIN,
            'access-control-request-method' => 'PATCH',
            'access-control-request-headers' => 'Authorization, X-TAG',
        ];
        $request = new Request('OPTIONS', '/item', $fields);
        $response = $handler($request, $this->context);
        Assert::same(204, $response->status);
        Assert::same(self::ORIGIN, $response->headers->get('access-control-allow-origin'));
        Assert::same('1', $response->headers->get('access-control-max-age'));
        Assert::same(null, $response->headers->get('access-control-expose-headers'));
        Assert::same('true', $response->headers->get('access-control-allow-credentials'));
        Assert::same('PATCH', $response->headers->get('access-control-allow-methods'));
        Assert::same('Authorization, X-TAG', $response->headers->get('access-control-allow-headers'));

        $response = $handler(new Request('PATCH', '/item', $fields), $this->context);
        Assert::same('ETag, X-Request-Id', $response->headers->get('access-control-expose-headers'));
        Assert::same(null, $response->headers->get('access-control-max-age'));
        Assert::same(404, $response->status);
        Assert::same(self::ORIGIN, $response->headers->get('access-control-allow-origin'));
    }

    public function wrapsRouteHandler(): void
    {
        $serve = static fn() => new Response(headers: ['vary' => 'Accept-Encoding']);
        $handler = Pipeline::wrap($serve, [new Cors(['*'])]);
        $router = new Router([new Route(['GET', 'OPTIONS'], '/item', $handler)]);
        $response = $router(new Request('GET', '/item', ['origin' => self::ORIGIN]), $this->context);
        Assert::same('*', $response->headers->get('access-control-allow-origin'));
        Assert::same('Accept-Encoding, Origin', $response->headers->get('vary'));

        foreach (['', [self::ORIGIN, self::ORIGIN]] as $origin) {
            $response = $router(new Request('GET', '/item', ['origin' => $origin]), $this->context);
            Assert::null($response->headers->get('access-control-allow-origin'));
        }

        $fields = [
            'origin' => self::ORIGIN,
            'access-control-request-method' => 'GET',
        ];
        $response = $router(new Request('OPTIONS', '/item', $fields), $this->context);
        Assert::same(204, $response->status);
        Assert::same(null, $response->headers->get('access-control-max-age'));

        $response = $router(new Request('OPTIONS', '/item'), $this->context);
        Assert::same(200, $response->status);
        Assert::same(null, $response->headers->get('access-control-allow-origin'));
    }

    public function appliesExposurePolicyToHandlerHeaders(): void
    {
        $cors = new Cors([self::ORIGIN]);
        $request = new Request('GET', '/', ['origin' => self::ORIGIN]);
        $serve = static fn() => new Response(headers: ['access-control-expose-headers' => 'X-Internal']);
        $response = Pipeline::wrap($serve, [$cors])($request, $this->context);
        Assert::same(null, $response->headers->get('access-control-expose-headers'));
    }

    public function disablesPreflightCaching(): void
    {
        $cors = new Cors(['*'], maxAge: ZERO_DURATION);
        $headers = ['origin' => self::ORIGIN, 'access-control-request-method' => 'GET'];
        $request = new Request('OPTIONS', '/', $headers);
        $response = Pipeline::wrap(static fn() => new Response(), [$cors])($request, $this->context);
        Assert::same('0', $response->headers->get('access-control-max-age'));
    }

    public function deniesUnlistedOriginMethodOrHeader(): void
    {
        $handler = Pipeline::wrap(static fn() => new Response(), [new Cors([self::ORIGIN])]);
        $fields = ['origin' => self::ORIGIN, 'access-control-request-method' => 'GET'];

        foreach ([
            ['origin' => 'https://other.example'],
            ['access-control-request-method' => 'DELETE'],
            ['access-control-request-headers' => 'authorization'],
        ] as $override) {
            $response = $handler(new Request('OPTIONS', '/', $override + $fields), $this->context);
            Assert::same(403, $response->status);
            Assert::same(null, $response->headers->get('access-control-allow-origin'));
        }

        $response = $handler(new Request('GET', '/', ['origin' => 'https://other.example']), $this->context);
        Assert::same(200, $response->status);
        Assert::same(null, $response->headers->get('access-control-allow-origin'));
        Assert::same('Origin', $response->headers->get('vary'));
    }

    public function rejectsWildcardWithCredentials(): void
    {
        Expect::exception(\ValueError::class);
        new Cors(['*'], credentials: true);
    }

    public function rejectsAnInvalidSecondMethod(): void
    {
        Expect::exception(\ValueError::class)->withMessage('CORS methods and header names must be explicit tokens.');
        new Cors(['*'], methods: ['GET', '*']);
    }

    public function rejectsNegativeCacheLifetimes(): void
    {
        Expect::exception(\ValueError::class)->withMessage('CORS max age must be non-negative.');
        new Cors(['*'], maxAge: ms(-1));
    }
}
