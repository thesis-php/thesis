<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;
use Thesis\Dispatcher;
use Thesis\Http\Body\InMemory;
use Thesis\Http\Method;
use Thesis\Http\Server\ErrorHandler\HtmlErrorHandler;
use Thesis\Http\Server\Middleware\Pipeline;
use Thesis\Http\Server\Router\MethodNotAllowed;
use Thesis\Http\Server\Router\Route;
use Thesis\Http\Server\Router\RouteFailure;
use Thesis\Http\Server\Router\RouteMatch;
use Thesis\Http\Server\Stub\CallbackMiddleware;
use Thesis\Http\Server\Stub\TextErrorHandler;
use Thesis\Http\Status;
use Uri\Rfc3986\Uri;
use function Thesis\Http\getRequest;
use function Thesis\Http\Internal\collectBody;
use function Thesis\Http\thrown;
use const Thesis\Http\Server\Router\ROUTE_MATCH;

#[Test]
final readonly class RouterTest
{
    private Context $context;

    public function __construct()
    {
        $this->context = new Context(new HtmlErrorHandler(), new Dispatcher());
    }

    public function listsOriginalRoutesInRegistrationOrder(): void
    {
        $user = new Route([Method::GET, Method::POST, Method::PUT], '/users/{id}', self::user(...));
        $current = Route::get('/users/me', self::user(...));
        $router = new Router(['user' => $user, 'current' => $current]);

        Assert::same($router->list, [$user, $current]);
    }

    public function choosesTheMostSpecificCompletePathBeforeTheMethod(): void
    {
        $router = new Router([
            new Route(Method::GET, '/users/{id}', self::user(...)),
            new Route(Method::POST, '/users/me', static fn() => new Response(body: 'me')),
            new Route(
                methods: Method::GET,
                pattern: '/{group}/me/{id}',
                handler: static fn($request, $context) => new Response(
                    body: implode('/', $context->get(ROUTE_MATCH)->params ?? []),
                ),
            ),
            new Route(Method::GET, '/users/{id}/info', static fn() => new Response(body: 'info')),
        ]);

        $head = new Request(Method::HEAD, new Uri('/users/a+b%20c'));
        Assert::same(collectBody($router($head, $this->context)->takeBody()), 'HEAD a+b c');
        $post = new Request(Method::POST, new Uri('/users/m%65'));
        Assert::same(collectBody($router($post, $this->context)->takeBody()), 'me');
        Assert::same(collectBody($router(getRequest('/users/me/info'), $this->context)->takeBody()), 'info');
        Assert::same(collectBody($router(getRequest('/users/me/42'), $this->context)->takeBody()), 'users/42');

        $response = $router(getRequest('/users/me'), $this->context);
        Assert::same($response->status, Status::METHOD_NOT_ALLOWED);
        Assert::same($response->headers->get('Allow'), 'POST, OPTIONS');
    }

    public function answersOptionsForTheSelectedPath(): void
    {
        $router = new Router([
            Route::get('/items/{id}', self::user(...)),
            Route::post('/items/latest', self::user(...)),
            Route::options('/custom', static fn(Request $request) => Response::text($request->body->readBytes())),
            Route::any('/proxy', static fn() => new Response(Status::NO_CONTENT)),
        ]);

        $body = new InMemory('options payload');
        $response = $router(new Request(Method::OPTIONS, '/items/latest', body: $body), $this->context);
        Assert::same($response->status, Status::OK);
        Assert::same($response->headers->get('Allow'), 'POST, OPTIONS');
        Assert::same(collectBody($response->takeBody()), '');
        Assert::null($body->read(1));
        $empty = new Request(Method::OPTIONS, '/items/42');
        $dynamic = $router($empty, $this->context);
        Assert::instanceOf(thrown($empty->body->readBytes(...)), \LogicException::class);
        Assert::same($dynamic->headers->get('Allow'), 'GET, HEAD, OPTIONS');

        $custom = $router(new Request(Method::OPTIONS, '/custom', body: 'custom'), $this->context);
        Assert::same(collectBody($custom->takeBody()), 'custom');
        $denied = $router(getRequest('/custom'), $this->context);
        Assert::same($denied->headers->get('Allow'), 'OPTIONS');
        Assert::same($router(new Request(Method::OPTIONS, '/proxy'), $this->context)->status, Status::NO_CONTENT);
        Assert::same($router(new Request(Method::OPTIONS, '/missing'), $this->context)->status, Status::NOT_FOUND);
    }

    public function answersOptionsWhenMiddlewareOwnsTheBody(): void
    {
        $router = new Router([Route::get('/spec', self::user(...))]);
        $request = new Request(Method::OPTIONS, '/spec', body: 'payload');
        $reader = $request->body->getIterator();

        Assert::same($router($request, $this->context)->status, Status::OK);
        Assert::same(iterator_to_array($reader), ['payload']);
    }

    public function returnsNotFoundForAnUnmatchedEmptyPath(): void
    {
        $router = new Router([]);
        $request = new Request(Method::GET, 'http://example.test');

        Assert::same($router($request, $this->context)->status, Status::NOT_FOUND);
    }

    public function formatsRoutingErrorsAndPreservesAllow(): void
    {
        $router = new Router([new Route(Method::POST, '/', static fn() => new Response())]);
        $context = new Context(new TextErrorHandler(), new Dispatcher());

        $response = $router(getRequest('/'), $context);
        Assert::same(collectBody($response->takeBody()), 'GET 405');
        Assert::same($response->headers->get('Allow'), 'POST, OPTIONS');
        Assert::same(collectBody($router(getRequest('/missing'), $context)->takeBody()), 'GET 404');
    }

    public function ordersOverlappingParameterizedShapesLeftToRight(): void
    {
        $router = new Router([
            new Route(Method::GET, '/{a}/{b}/info', static fn() => new Response(body: 'info')),
            new Route(Method::GET, '/{a}/files/{b}', static fn() => new Response(body: 'files')),
            new Route(Method::GET, '/users/{a}/{b}', static fn() => new Response(body: 'users')),
        ]);

        Assert::same(collectBody($router(getRequest('/users/files/1'), $this->context)->takeBody()), 'users');
        Assert::same(collectBody($router(getRequest('/other/files/1'), $this->context)->takeBody()), 'files');
        Assert::same(collectBody($router(getRequest('/one/two/info'), $this->context)->takeBody()), 'info');
    }

    public function prefersExplicitStaticHeadAndKeepsNumericMethodsAsStrings(): void
    {
        $router = new Router([
            new Route('123', '/', static fn() => new Response(body: 'numeric')),
            new Route(Method::GET, '/', static fn() => new Response(body: 'get')),
            new Route(Method::HEAD, '/', static fn() => new Response(body: 'head')),
        ]);
        $uri = new Uri('/');

        Assert::same(collectBody($router(new Request(Method::HEAD, $uri), $this->context)->takeBody()), 'head');
        Assert::same(collectBody($router(new Request('123', $uri), $this->context)->takeBody()), 'numeric');

        $response = $router(new Request(Method::POST, $uri), $this->context);
        Assert::same($response->status, Status::METHOD_NOT_ALLOWED);
        Assert::same($response->headers->get('Allow'), '123, GET, HEAD, OPTIONS');
        $result = $router->match(new Request(Method::POST, $uri));
        Assert::instanceOf($result, MethodNotAllowed::class);
        Assert::same($result->allowedMethods, ['123', 'GET', 'HEAD']);
        $dynamic = new Router([new Route('123', '/{name}/view', self::user(...))]);
        $result = $dynamic->match(getRequest('/sample/view'));
        Assert::instanceOf($result, MethodNotAllowed::class);
        Assert::same($result->allowedMethods, ['123']);
    }

    public function fallsBackToAnyMethodOnlyOnTheSelectedPath(): void
    {
        $forward = static fn(Request $request) => new Response(body: $request->method);
        $get = static fn() => new Response(body: 'local');
        $fallback = Route::any('/storage/{path+}', $forward);
        $router = new Router([
            $fallback,
            new Route(Method::GET, '/storage/{name+}', $get),
            Route::get('/storage/status', $get),
            new Route('*', '/exact[/]', $get),
            new Route(null, '/exact[/]', $forward),
        ]);

        $custom = new Request('PROPFIND', new Uri('/storage/a.txt'));
        Assert::same(collectBody($router($custom, $this->context)->takeBody()), 'PROPFIND');
        $match = $router->match($custom);
        Assert::instanceOf($match, RouteMatch::class);
        Assert::same($match->route, $fallback);
        Assert::same($match->method, 'PROPFIND');
        Assert::same($match->params, ['path' => 'a.txt']);
        Assert::same(self::matched($router, new Request('HEAD', $custom->uri))->method, 'GET');
        $denied = $router(new Request('DELETE', new Uri('/storage/status')), $this->context);
        Assert::same($denied->status, 405);
        Assert::same($denied->headers->get('Allow'), 'GET, HEAD, OPTIONS');
        $exact = new Uri('/exact/');
        Assert::same(collectBody($router(new Request('*', $exact), $this->context)->takeBody()), 'local');
        Assert::same(self::matched($router, new Request('HEAD', $exact))->method, 'HEAD');
    }

    public function keepsTheRequestMethodAndDefaultsOnADynamicFallback(): void
    {
        $handler = static fn() => new Response();
        $route = new Route(null, '/{group}/items/{id?}', $handler, defaults: ['id' => 'latest']);
        Assert::null($route->methods);
        $router = new Router([$route]);
        $match = self::matched($router, new Request('HEAD', new Uri('/news/items')));
        Assert::same($match->method, 'HEAD');
        Assert::same($match->params, ['group' => 'news', 'id' => 'latest']);
        Assert::same(self::matched($router, getRequest('/news/items/42'))->params, ['group' => 'news', 'id' => '42']);
    }

    public function rejectsDuplicateFallbackShapes(): void
    {
        $handler = static fn() => new Response();
        Expect::exception(\ValueError::class)->withMessage('Duplicate fallback route /{b}.');
        new Router([new Route(null, '/{a}', $handler), new Route(null, '/{b}', $handler)]);
    }

    public function decodesOnceAndPreservesSegmentBoundaries(): void
    {
        $router = new Router([
            new Route(
                methods: Method::GET,
                pattern: '/{value}',
                handler: static fn($request, $context) => new Response(
                    body: $context->get(ROUTE_MATCH)?->param('value') ?? '',
                ),
            ),
        ]);

        foreach (['/%2f', '/a%2Fb', '/%00'] as $path) {
            Assert::same($router(getRequest($path), $this->context)->status, Status::BAD_REQUEST);
        }

        foreach (['/%252F' => '%2F', '/%2e%2e' => '..', '/%3F' => '?'] as $path => $value) {
            $request = getRequest($path);
            Assert::same(collectBody($router($request, $this->context)->takeBody()), $value);
        }

        foreach (['/', '/x/'] as $path) {
            Assert::same($router(getRequest($path), $this->context)->status, Status::NOT_FOUND);
        }
    }

    public function restoresOuterMatchWhenANestedRouteThrows(): void
    {
        $error = new \RuntimeException();
        $inner = new Router([Route::get('/{inner}', static fn() => throw $error)]);
        $outer = new Router([Route::get('/{outer}', static function ($request, $context) use ($inner, $error) {
            Assert::same(thrown(static fn() => $inner($request, $context)), $error);
            Assert::same($context->get(ROUTE_MATCH)?->param('outer'), 'item');

            throw $error;
        })]);
        $request = getRequest('/item');
        Assert::same(thrown(fn() => $outer($request, $this->context)), $error);
        Assert::null($this->context->get(ROUTE_MATCH));
    }

    public function keepsNestedMatchesIndependent(): void
    {
        $get = new Request(Method::HEAD, new Uri('/a/items/42'));
        $inner = new Router([
            new Route(Method::GET, '/{group}/items/{name}', function ($request, $context) use ($get) {
                Assert::same($request, $get);
                Assert::same($context->dispatcher, $this->context->dispatcher);
                Assert::same($context->get(ROUTE_MATCH)?->params, ['group' => 'a', 'name' => '42']);

                Assert::same($context->get(ROUTE_MATCH)?->param('name'), '42');
                Assert::null($context->get(ROUTE_MATCH)?->param('team'));

                return new Response();
            }),
        ]);
        $outer = static function (Request $request, Context $context) use ($inner) {
            $response = $inner($request, $context);
            $match = $context->get(ROUTE_MATCH);
            Assert::instanceOf($match, RouteMatch::class);
            Assert::same($match->method, Method::GET);
            Assert::same($match->route->pattern, '/{team}/items/{item}');
            Assert::null($match->param('missing'));
            Assert::same($match->params, ['team' => 'a', 'item' => '42']);

            return $response;
        };
        $outer = Pipeline::wrap($outer, [
            new CallbackMiddleware(static function ($request, $context, $pipeline) {
                Assert::same($context->get(ROUTE_MATCH)?->param('team'), 'a');

                return $pipeline->proceed();
            }),
        ]);
        $router = new Router((static function () use ($outer) {
            yield new Route([Method::POST, Method::GET], '/{team}/items/{item}', $outer);
            yield new Route(Method::PUT, '/{group}/items/{name}', static fn() => new Response());
        })());
        Assert::same($router($get, $this->context)->status, Status::OK);
        Assert::null($this->context->get(ROUTE_MATCH));
        $response = $router(new Request('get', $get->uri), $this->context);
        Assert::same($response->status, Status::METHOD_NOT_ALLOWED);
        Assert::same($response->headers->get('Allow'), 'POST, GET, PUT, HEAD, OPTIONS');
        Assert::same($router(getRequest('/a/items/'), $this->context)->status, Status::NOT_FOUND);
    }

    public function matchesTheRootWhenAnAbsoluteUriHasAnEmptyPath(): void
    {
        $router = new Router([new Route(Method::GET, '/', static fn() => new Response(Status::NO_CONTENT))]);

        foreach (['http://example.test', 'http://example.test?q=1', 'http://example.test/'] as $uri) {
            Assert::same($router(getRequest($uri), $this->context)->status, Status::NO_CONTENT);
        }

        $options = new Request(Method::OPTIONS, new Uri('http://example.test'));
        $connect = new Request(Method::CONNECT, new Uri('//example.test:443'));
        Assert::same($router($options, $this->context)->status, Status::NO_CONTENT);
        Assert::same($router($connect, $this->context)->status, Status::NOT_IMPLEMENTED);
        $connect = new Request(Method::CONNECT, 'http://example.test');
        Assert::same($router($connect, $this->context)->status, Status::NOT_IMPLEMENTED);
        Assert::same($router->match(getRequest('?q=1')), RouteFailure::NotFound);
        $options = new Request(Method::OPTIONS, 'http://example.test?q=1');
        Assert::same($router($options, $this->context)->status, Status::OK);
    }

    public function rejectsDuplicateShapesForTheSameMethod(): void
    {
        Expect::exception(\ValueError::class)->withMessage('Duplicate route GET /{name}/sub/{part}.');
        new Router([
            new Route(Method::GET, '/{id}/sub/{part}', static fn() => new Response()),
            new Route(Method::GET, '/{name}/sub/{part}', static fn() => new Response()),
        ]);
    }

    /**
     * @return iterable<string, array{non-empty-string, string, string}>
     */
    public static function invalidRoutes(): iterable
    {
        yield 'optional before literal' => [
            'GET',
            '/{id?}/end',
            "Optional parameters must be trailing in '/{id?}/end'.",
        ];
        yield 'nonfinal remainder' => ['GET', '/{id*}/end', "Invalid remainder in '/{id*}/end'."];
        yield 'invalid method' => ['GE T', '/', "Invalid HTTP method 'GE T'."];
        yield 'newline in method' => ["GET\n", '/', "Invalid HTTP method 'GET\n'."];
        yield 'newline in name' => [Method::GET, "/{id\n}", "Invalid parameter '{id\n}' in '/{id\n}'."];
        yield 'leading digit in name' => [Method::GET, '/{1x}', "Invalid parameter '{1x}' in '/{1x}'."];
        yield 'relative path' => [Method::GET, 'abc', "Invalid route pattern 'abc'."];
        yield 'NUL in pattern' => [Method::GET, "/a\0b", "Invalid route pattern '/a\0b'."];
        yield 'empty name' => [Method::GET, '/{}', "Invalid parameter '{}' in '/{}'."];
        yield 'numeric name' => [Method::GET, '/{42}', "Invalid parameter '{42}' in '/{42}'."];
        yield 'punctuation in name' => [Method::GET, '/{id!}', "Invalid parameter '{id!}' in '/{id!}'."];
    }

    /**
     * @param non-empty-string $method
     */
    #[DataProvider('invalidRoutes')]
    public function rejectsInvalidDefinitions(string $method, string $pattern, string $message): void
    {
        Expect::exception(\ValueError::class)->withMessage($message);
        new Router([new Route($method, $pattern, static fn() => new Response())]);
    }

    public function rejectsDuplicateStaticRoutes(): void
    {
        Expect::exception(\ValueError::class)->withMessage('Duplicate route GET /about.');
        new Router([
            new Route(Method::GET, '/about', static fn() => new Response()),
            new Route(Method::GET, '/about', static fn() => new Response()),
        ]);
    }

    public function rejectsRequirementsAndDefaultsForMissingParametersOnALiteralRoute(): void
    {
        foreach ([
            Route::get('/fixed', self::user(...), requirements: ['id' => '\d+']),
            Route::get('/fixed', self::user(...), defaults: ['id' => 'one']),
            Route::get('/fixed', self::user(...), requirements: ['id' => '\d+'], defaults: ['id' => '1']),
        ] as $route) {
            Assert::same(thrown(static fn() => new Router([$route]))->getMessage(), "Unknown parameter in '/fixed'.");
        }
    }

    public function rejectsDuplicateTrailingParameters(): void
    {
        Expect::exception(\ValueError::class)->withMessage('Duplicate route GET /users/{name}.');
        new Router([
            new Route(Method::GET, '/users/{id}', static fn() => new Response()),
            new Route(Method::GET, '/users/{name}', static fn() => new Response()),
        ]);
    }

    public function rejectsRepeatedParameterNamesAtStartup(): void
    {
        Expect::exception(\ValueError::class)->withMessage("Invalid parameter '{id}' in '/{id}/{id}'.");
        new Router([new Route(Method::GET, '/{id}/{id}', static fn() => new Response())]);
    }

    public function looksUpOptionalCompoundAndRemainderParametersWithoutDispatch(): void
    {
        $handler = static fn() => throw new \LogicException('Unexpected dispatch.');
        $router = new Router([
            new Route('GET', '/archive/{year?}/{month?}', $handler, defaults: ['month' => '01']),
            new Route('GET', '/files/{path*}', $handler),
            new Route('GET', '/reports/{year}-{month}.csv', $handler, requirements: ['year' => '[0-9]{4}']),
            new Route('GET', '/assets/{path+}', $handler, requirements: ['path' => '[a-z/]+']),
        ]);
        Assert::same(self::matched($router, getRequest('/archive'))->params, ['month' => '01']);
        Assert::same(
            actual: self::matched($router, getRequest('/archive/2026/11'))->params,
            expected: ['year' => '2026', 'month' => '11'],
        );
        Assert::same(self::matched($router, getRequest('/files'))->params, ['path' => '']);
        Assert::same(self::matched($router, getRequest('/files/a/b/'))->params, ['path' => 'a/b/']);
        Assert::same($router->match(getRequest('/assets/')), RouteFailure::NotFound);
        Assert::same($router->match(getRequest('/assets/a/42')), RouteFailure::NotFound);
        Assert::same(self::matched($router, getRequest('/assets/a'))->params, ['path' => 'a']);
        $report = self::matched($router, getRequest('/reports/2026-11.csv'));
        Assert::same($report->params, ['year' => '2026', 'month' => '11']);
        Assert::same($router->match(getRequest('/reports/current-11.csv')), RouteFailure::NotFound);
    }

    public function matchesOneOptionalTrailingSlash(): void
    {
        $handler = static fn() => new Response();
        $router = new Router([
            new Route('GET', '/docs[/]', $handler),
            new Route('GET', '/archive/{year?}[/]', $handler),
        ]);
        Assert::same(self::matched($router, getRequest('/docs'))->route->pattern, '/docs[/]');
        Assert::same(self::matched($router, getRequest('/docs/'))->route->pattern, '/docs[/]');
        Assert::same($router->match(getRequest('/docs//')), RouteFailure::NotFound);
        Assert::same(self::matched($router, getRequest('/archive/'))->params, []);
        Assert::same(self::matched($router, getRequest('/archive/2026/'))->params, ['year' => '2026']);
    }

    public function rejectsAnExplicitRouteCoveredByAnOptionalSlash(): void
    {
        $handler = static fn() => new Response();
        Expect::exception(\ValueError::class)->withMessage('Duplicate route GET /docs/{name}/.');
        new Router([
            new Route('GET', '/docs/{id}[/]', $handler),
            new Route('GET', '/docs/{name}/', $handler),
        ]);
    }

    public function prefersTheShortestCompleteSplitBetweenAdjacentParameters(): void
    {
        $router = new Router([new Route(
            'GET',
            '/{first}{second}{third}.txt',
            static fn() => new Response(),
            requirements: ['first' => '[0-9]+', 'second' => '\d{2,3}'],
        )]);
        $match = self::matched($router, getRequest('/123456.txt'));
        Assert::same($match->params, ['first' => '1', 'second' => '23', 'third' => '456']);
        Assert::same($router->match(getRequest('/123.txt')), RouteFailure::NotFound);
        Assert::same($router->match(getRequest('/123456.txt.bak')), RouteFailure::NotFound);
    }

    public function retriesCompoundRequirementsOnlyWhenTheCombinedMatchExceedsTheBacktrackLimit(): void
    {
        $router = new Router([
            Route::get(
                pattern: '/{first}{second}{third}.txt',
                handler: self::user(...),
                requirements: ['first' => '[0-9]+', 'second' => '[0-9]+'],
            ),
            Route::get(
                pattern: '/numbers/{first}{second}',
                handler: self::user(...),
                requirements: ['first' => '[0-9]+', 'second' => '[k]+'],
            ),
        ]);
        $limit = \ini_get('pcre.backtrack_limit');
        \assert($limit !== false);
        ini_set('pcre.backtrack_limit', '5');

        try {
            $match = self::matched($router, getRequest('/123456.txt'));
            Assert::same($match->params, ['first' => '1', 'second' => '2', 'third' => '3456']);

            ini_set('pcre.backtrack_limit', '1');
            Assert::same($router->match(getRequest('/numbers/1234Q')), RouteFailure::NotFound);
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    public function fallsBackToIndividualRequirementsWhenTheCombinedPatternIsTooLarge(): void
    {
        $prefix = str_repeat('x', 64 * 1024);
        $router = new Router([Route::get('/' . $prefix . '{first}{second}', self::user(...))]);

        Assert::same($router->match(getRequest('/other')), RouteFailure::NotFound);
    }

    public function keepsCaptureGroupsLocalToEachRequirement(): void
    {
        $handler = static fn() => new Response();
        $repeat = '([a-z])\1';
        $named = '(?<p1>[0-9]+)';
        $router = new Router([
            new Route('GET', '/single/{x}', $handler, requirements: ['x' => $named]),
            new Route('GET', '/pair/{x}-{y}', $handler, requirements: ['x' => $repeat, 'y' => $named]),
            new Route('GET', '/tail/{x+}', $handler, requirements: ['x' => $repeat]),
        ]);
        Assert::same(self::matched($router, getRequest('/single/123'))->params, ['x' => '123']);
        Assert::same(self::matched($router, getRequest('/pair/aa-123'))->params, ['x' => 'aa', 'y' => '123']);
        Assert::same($router->match(getRequest('/pair/ab-123')), RouteFailure::NotFound);
        Assert::same(self::matched($router, getRequest('/tail/aa'))->params, ['x' => 'aa']);
    }

    public function treatsPunctuationAsLiteralAroundCompoundParameters(): void
    {
        $router = new Router([new Route(
            'GET',
            '/v.{name}+{part}.{revision}.txt',
            static fn() => new Response(),
            requirements: ['part' => '\d', 'revision' => '\d+'],
        )]);
        Assert::same(
            self::matched($router, getRequest('/v.lib+2.34.txt'))->params,
            ['name' => 'lib', 'part' => '2', 'revision' => '34'],
        );

        foreach ([
            '/vXlib+2.34.txt',
            '/v.lib+2X34.txt',
            '/v.lib+2.34Xtxt',
            '/v.lib+22.34.txt',
            '/v.lib+.34.txt',
        ] as $path) {
            Assert::same($router->match(getRequest($path)), RouteFailure::NotFound);
        }
    }

    public function searchesLaterSeparatorsWhenTheRemainingRequirementFails(): void
    {
        $router = new Router([new Route(
            'GET',
            '/pre{key}-{value}end',
            static fn() => new Response(),
            requirements: ['value' => '([a-z])\1'],
        )]);
        Assert::same(self::matched($router, getRequest('/prea-b-ccend'))->params, ['key' => 'a-b', 'value' => 'cc']);

        foreach (['/pre-ccend', '/prea-end', '/prea-b-cdend', '/a-ccend', '/prea-cc'] as $path) {
            Assert::same($router->match(getRequest($path)), RouteFailure::NotFound);
        }
    }

    public function requiresNonEmptyCapturesEvenWhenARequirementAcceptsTheEmptyString(): void
    {
        $router = new Router([
            Route::get('/file/pre{id}.txt', self::user(...), requirements: ['id' => '.*']),
            Route::get('/pair/{first}-{second}end', self::user(...), requirements: ['second' => '(?:a|b)*']),
            Route::get('/short/{first}-{second}', self::user(...), requirements: ['second' => '(?:a|b)']),
        ]);
        Assert::same(self::matched($router, getRequest('/file/preQ.txt'))->params, ['id' => 'Q']);
        Assert::same($router->match(getRequest('/file/pre.txt')), RouteFailure::NotFound);
        Assert::same(self::matched($router, getRequest('/pair/x-aend'))->params, ['first' => 'x', 'second' => 'a']);
        Assert::same($router->match(getRequest('/pair/x-end')), RouteFailure::NotFound);
        Assert::same($router->match(getRequest('/pair/x_aend')), RouteFailure::NotFound);
        Assert::same(self::matched($router, getRequest('/short/x-a'))->params, ['first' => 'x', 'second' => 'a']);
    }

    public function preservesAnEmptyLiteralBeforeAnOmittedRootSuffix(): void
    {
        $handler = static fn() => new Response();

        foreach (['//{id?}' => [], '//{tail*}' => ['tail' => '']] as $pattern => $params) {
            $router = new Router([new Route('GET', $pattern, $handler)]);
            Assert::same(self::matched($router, getRequest('/'))->params, $params);
        }
    }

    public function prefersTheEmptyRootLiteralToAnOmittedRootParameter(): void
    {
        $handler = static fn() => new Response();
        $optional = Route::get('/{id?}', $handler, defaults: ['id' => 'root']);
        $literal = Route::get('//{tail*}', $handler);
        $router = new Router([$optional, $literal]);

        $match = self::matched($router, getRequest('/'));
        Assert::same($match->route, $literal);
        Assert::same($match->params, ['tail' => '']);
        Assert::same(self::matched(new Router([$optional]), getRequest('/'))->params, ['id' => 'root']);
    }

    public function prefersAnOmittedOptionalSegmentToAnEmptyRemainder(): void
    {
        $handler = static fn() => new Response();
        $router = new Router([
            Route::get('/items/{id?}', $handler, defaults: ['id' => 'latest']),
            Route::get('/items/{tail*}', $handler),
        ]);

        Assert::same(self::matched($router, getRequest('/items'))->params, ['id' => 'latest']);
    }

    public function choosesTheCompletePathAcrossDynamicBranches(): void
    {
        $handler = static fn() => new Response();
        $router = new Router([
            new Route('GET', '/items/{value}', $handler),
            new Route('GET', '/items/{path*}', $handler),
            Route::post('/items/{id}', $handler, requirements: ['id' => '[0-9]+']),
            new Route('GET', '/items/{key}.csv/detail', $handler),
        ]);

        $response = $router(getRequest('/items/42'), $this->context);
        Assert::same($response->status, Status::METHOD_NOT_ALLOWED);
        Assert::same($response->headers->get('Allow'), 'POST, OPTIONS');
        Assert::same(self::matched($router, getRequest('/items/a.csv'))->params, ['value' => 'a.csv']);
        Assert::same(self::matched($router, getRequest('/items/a.csv/detail'))->params, ['key' => 'a']);
        Assert::same(self::matched($router, getRequest('/items/a.csv/other'))->params, ['path' => 'a.csv/other']);
        Assert::same($router->match(getRequest('/items/a%2Fb')), RouteFailure::BadPath);
    }

    public function keepsOuterCapturesWhenAFollowingLiteralBranchDoesNotMatch(): void
    {
        $handler = static fn() => new Response();
        $router = new Router([
            new Route('GET', '/{group}/literal/single', $handler),
            new Route('GET', '/{group}/{left}-{right}/item', $handler),
            new Route('GET', '/{group}/{name}/detail', $handler),
            new Route('GET', '/{group}/{path+}', $handler, requirements: ['path' => '[a-z/]+']),
            new Route('GET', '/{group}/{rest*}', $handler),
        ]);

        foreach ([
            '/g/literal/single' => ['group' => 'g'],
            '/g/literal/detail' => ['group' => 'g', 'name' => 'literal'],
            '/g/a-b/item' => ['group' => 'g', 'left' => 'a', 'right' => 'b'],
            '/g/a-b/detail' => ['group' => 'g', 'name' => 'a-b'],
            '/g/literal/other' => ['group' => 'g', 'path' => 'literal/other'],
            '/g/literal/2' => ['group' => 'g', 'rest' => 'literal/2'],
            '/g' => ['group' => 'g', 'rest' => ''],
        ] as $uri => $parameters) {
            Assert::same(self::matched($router, getRequest($uri))->params, $parameters);
        }
    }

    public function fallsBackFromAnIncompleteLiteralPath(): void
    {
        $handler = static fn() => new Response();
        $router = new Router([
            Route::get('/files/index/{view}/complete', $handler),
            Route::get('/files/{tail*}', $handler),
            Route::get('/formats/plain.csv/{view}/view', $handler),
            Route::get('/formats/{name}.csv/show', $handler),
            Route::get('/mixed/plain.csv/{view}/view', $handler),
            Route::get('/mixed/{name}.csv/show', $handler),
            Route::get('/mixed/{item}/meta', $handler),
            Route::get('/sections/{name}/info', $handler),
            Route::get('/sections//{id}/info', $handler),
        ]);

        Assert::same(self::matched($router, getRequest('/files/index/other'))->params, ['tail' => 'index/other']);
        Assert::same(self::matched($router, getRequest('/formats/plain.csv/show'))->params, ['name' => 'plain']);
        Assert::same(self::matched($router, getRequest('/mixed/plain.csv/show'))->params, ['name' => 'plain']);
        Assert::same(self::matched($router, getRequest('/sections//42/info'))->params, ['id' => '42']);
    }

    public function indexesOnlyCompleteRoutesWithALiteralPrefix(): void
    {
        $handler = static fn() => new Response();
        $router = new Router([
            Route::get('/groups/{group}/{name}', $handler),
            Route::get('/deep/{group}/{name}/detail', $handler),
            Route::get('/docs/{name}/detail', $handler),
            Route::get('/notes/{name}', $handler),
            Route::get('//other/{name}', $handler),
            Route::get('/entries/{name}', $handler),
            Route::get('/entries/report/{version?}', $handler, defaults: ['version' => 'latest']),
        ]);

        $match = self::matched($router, getRequest('/groups/%7Bgroup%7D/a'));
        Assert::same($match->params, ['group' => '{group}', 'name' => 'a']);
        Assert::same($router->match(getRequest('/deep/%7Bgroup%7D/%7Bname%7D/a')), RouteFailure::NotFound);
        Assert::same($router->match(getRequest('/docs/a')), RouteFailure::NotFound);
        Assert::same($router->match(getRequest('/docs/%7Bname%7D/a')), RouteFailure::NotFound);
        Assert::same($router->match(getRequest('/notes/')), RouteFailure::NotFound);
        Assert::same($router->match(getRequest('/notes//a')), RouteFailure::NotFound);
        Assert::same($router->match(getRequest('/notes///a')), RouteFailure::NotFound);
        Assert::same($router->match(getRequest('/other/a')), RouteFailure::NotFound);
        Assert::same(self::matched($router, getRequest('/entries/report'))->params, ['version' => 'latest']);
    }

    public function preservesAllMethodsWhenDifferentRoutesShareAParameterNode(): void
    {
        $handler = static fn() => new Response();
        $router = new Router([
            Route::get('/items/{code}', $handler),
            Route::post('/items/{name}', $handler),
            Route::get('/items/{code}/detail', $handler),
            Route::get('/items/{number}', $handler, requirements: ['number' => '[0-9]+']),
            Route::post('/items/{id}', $handler, requirements: ['id' => '[0-9]+']),
            Route::get('/files/{path+}', $handler),
            Route::post('/files/{file+}', $handler),
        ]);

        foreach ([
            ['GET', '/items/abc', ['code' => 'abc']],
            ['POST', '/items/abc', ['name' => 'abc']],
            ['GET', '/items/42', ['number' => '42']],
            ['POST', '/items/42', ['id' => '42']],
            ['GET', '/items/abc/detail', ['code' => 'abc']],
            ['GET', '/files/a/b', ['path' => 'a/b']],
            ['POST', '/files/a/b', ['file' => 'a/b']],
        ] as [$method, $uri, $parameters]) {
            Assert::same(self::matched($router, new Request($method, $uri))->params, $parameters);
        }
    }

    public function keepsBothMethodsOnEveryOptionalPath(): void
    {
        $handler = static fn() => new Response();
        $router = new Router([
            new Route('GET', '/items/{key?}[/]', $handler, defaults: ['key' => 'get']),
            new Route('POST', '/items/{key?}[/]', $handler, defaults: ['key' => 'post']),
            new Route('GET', '/archive/{path*}', $handler, requirements: ['path' => '[a-z/]*']),
            new Route('POST', '/archive/{path*}', $handler, requirements: ['path' => '[a-z/]*']),
        ]);

        foreach (['GET', 'POST'] as $method) {
            foreach (['/items', '/items/', '/items/a', '/items/a/'] as $path) {
                $match = self::matched($router, new Request($method, $path));
                Assert::same($match->params, ['key' => str_contains($path, '/a') ? 'a' : strtolower($method)]);
            }

            foreach (['/archive' => '', '/archive/a/b' => 'a/b'] as $path => $tail) {
                $match = self::matched($router, new Request($method, $path));
                Assert::same($match->params, ['path' => $tail]);
            }
        }
    }

    public function matchesConstrainedRemaindersInRegistrationOrder(): void
    {
        $handler = static fn() => new Response();
        $letters = Route::get('/files/{letters+}', $handler, requirements: ['letters' => '[a-z/]*']);
        $all = Route::get('/files/{all*}', $handler, requirements: ['all' => '.*']);
        $router = new Router([$letters, $all]);

        Assert::same(self::matched($router, getRequest('/files/abc/xyz'))->route, $letters);
        Assert::same(self::matched($router, getRequest('/files/123'))->route, $all);
        Assert::same(self::matched($router, getRequest('/files'))->params, ['all' => '']);
    }

    public function separatesParameterizedSegmentsThatHaveDifferentLiteralText(): void
    {
        $handler = static fn() => new Response();
        $router = new Router([
            Route::get('/code/pre-{x}', $handler),
            Route::get('/code/post-{y}', $handler),
            Route::get('/code/{z}', $handler),
        ]);

        foreach (['pre-p' => 'x', 'post-p' => 'y', 'p' => 'z'] as $path => $name) {
            Assert::same(self::matched($router, getRequest("/code/{$path}"))->params, [$name => 'p']);
        }
    }

    public function servesThesisRequests(): void
    {
        $handler = new Router([
            new Route(
                methods: Method::GET,
                pattern: '/{id}',
                handler: static fn($request, $context) => new Response(
                    body: $context->get(ROUTE_MATCH)?->param('id') ?? '',
                ),
            ),
            new Route(Method::HEAD, '/{id}', static fn() => new Response(Status::NO_CONTENT)),
        ]);
        $missing = $handler(getRequest('/two/parts'), $this->context);
        Assert::same($missing->status, Status::NOT_FOUND);
        Assert::null($missing->headers->get('Allow'));
        Assert::same($handler(getRequest('/a%2Fb'), $this->context)->status, Status::BAD_REQUEST);
        $uri = new Uri('/abc?q=unused');
        Assert::same(collectBody($handler(new Request(Method::GET, $uri), $this->context)->takeBody()), 'abc');
        Assert::same($handler(new Request(Method::HEAD, $uri), $this->context)->status, Status::NO_CONTENT);
        $response = $handler(new Request(Method::POST, $uri), $this->context);
        Assert::same($response->status, Status::METHOD_NOT_ALLOWED);
        Assert::same($response->headers->get('allow'), 'GET, HEAD, OPTIONS');
    }

    private static function user(Request $request, Context $context): Response
    {
        return new Response(body: $request->method . ' ' . ($context->get(ROUTE_MATCH)?->param('id') ?? ''));
    }

    private static function matched(Router $router, Request $request): RouteMatch
    {
        $result = $router->match($request);
        Assert::instanceOf($result, RouteMatch::class);

        return $result;
    }
}
