<?php

declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Http\ContentCoding\Gzip;
use Thesis\Http\Headers;
use Thesis\Http\Method;
use Thesis\Http\Server;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Config\TcpEndpoint;
use Thesis\Http\Server\Context;
use Thesis\Http\Server\Middleware\EncodeResponse;
use Thesis\Http\Server\Middleware\Pipeline;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;
use Thesis\Http\Server\Router;
use Thesis\Http\Server\Router\Route;
use Thesis\Http\Server\StaticFiles;
use Thesis\Http\Status;
use Thesis\Net\Certificate;
use Thesis\Net\InetAddress;
use Thesis\Net\ServerTls;
use function Thesis\Async\async;
use function Thesis\Async\awaitShutdownSignal;
use function Thesis\Async\delay;
use function Thesis\exceptionally;
use function Thesis\Time\ms;
use const Thesis\Http\Server\Router\ROUTE_MATCH;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

// From the monorepo root, set ARENA to your HttpArena checkout and run:
// docker compose run --rm -p 127.0.0.1:8080:8080 -p 127.0.0.1:8081:8081 \
//   -v "$ARENA/data:/data:ro" -v "$ARENA/certs:/certs:ro" \
//   php php packages/http-server/examples/http-arena.php
// curl --noproxy localhost -ksS 'https://localhost:8081/json/5?m=3'

/** @var list<array{price: int, quantity: int, ...}> */
$dataset = json_decode(
    json: exceptionally(static fn() => file_get_contents('/data/dataset.json')),
    associative: true,
    flags: JSON_THROW_ON_ERROR,
);

$maxBodyBytes = 16 * 1024 * 1024;
$router = new Router([
    new Route([Method::GET, Method::POST], '/baseline11', static function (Request $request) {
        $a = filter_var($request->query['a'] ?? null, FILTER_VALIDATE_INT);
        $b = filter_var($request->query['b'] ?? null, FILTER_VALIDATE_INT);

        if ($a === false || $b === false) {
            return new Response(status: Status::BAD_REQUEST);
        }

        $sum = $a + $b;

        if ($request->method === Method::POST) {
            $c = filter_var($request->body->readBytes(), FILTER_VALIDATE_INT);

            if ($c === false) {
                return new Response(status: Status::BAD_REQUEST);
            }

            $sum += $c;
        }

        return new Response(
            headers: new Headers(['Content-Type' => 'text/plain']),
            body: (string) $sum,
        );
    }),
    Route::get('/delay/{ms}', static function (Request $request, Context $context) {
        $ms = filter_var($context->get(ROUTE_MATCH)?->param('ms'), FILTER_VALIDATE_INT);

        if ($ms === false || $ms < 0) {
            return new Response(status: Status::BAD_REQUEST);
        }

        delay(ms($ms));

        return new Response(
            headers: ['Content-Type' => 'text/plain'],
            body: (string) $ms,
        );
    }),
    Route::get('/pipeline', static fn() => new Response(
        headers: ['Content-Type' => 'text/plain'],
        body: 'ok',
    )),
    Route::get('/json/{count}', Pipeline::wrap(
        handler: static function (Request $request, Context $context) use ($dataset) {
            $count = filter_var($context->get(ROUTE_MATCH)?->param('count'), FILTER_VALIDATE_INT);
            $multiplier = filter_var($request->query['m'] ?? null, FILTER_VALIDATE_INT);

            if ($count === false || $count < 1 || $count > count($dataset) || $multiplier === false) {
                return new Response(status: Status::BAD_REQUEST);
            }

            $items = [];

            foreach ($dataset as $i => $item) {
                if ($i === $count) {
                    break;
                }

                $item['total'] = $item['price'] * $item['quantity'] * $multiplier;
                $items[] = $item;
            }

            return Response::json(['items' => $items, 'count' => $count]);
        },
        middleware: [new EncodeResponse([new Gzip()])],
    )),
    Route::post('/echo', static fn(Request $request) => $request
        ->echo()
        ->withHeader('Content-Type', 'application/octet-stream')),
    Route::get('/spec', static fn() => new Response(headers: ['Content-Type' => 'text/plain'], body: 'spec ok')),
    Route::options('/spec', static function (Request $request) {
        iterator_count($request->body);

        return new Response(headers: ['Allow' => 'GET, HEAD, POST, OPTIONS']);
    }),
    Route::post('/spec', static fn(Request $request) => new Response(
        headers: ['Content-Type' => 'application/octet-stream'],
        body: $request->body->readBytes(limit: $maxBodyBytes),
    )),
    new Route([Method::GET, Method::POST], '/spec/headers', static function (Request $request) {
        iterator_count($request->body);

        $lines = [];
        $host = $request->uri->getRawHost();

        if ($host !== null) {
            $port = $request->uri->getPort();
            $lines[] = 'Host: ' . $host . ($port === null ? '' : ":{$port}");
        }

        foreach ($request->headers as $name => $values) {
            foreach ($values as $value) {
                $lines[] = "{$name}: {$value}";
            }
        }

        return new Response(
            headers: ['Content-Type' => 'text/plain'],
            body: implode("\n", $lines),
        );
    }),
    new StaticFiles('/data/static')->mount(prefix: '/static'),
]);

$server = new Server(
    config: new Config(maxBodyBytes: $maxBodyBytes, endpoints: [
        new TcpEndpoint(
            address: new InetAddress('0.0.0.0', 8080),
            backlog: 4096,
            reusePort: true,
            maxConnections: 32_000,
        ),
        new TcpEndpoint(
            address: new InetAddress('0.0.0.0', 8081),
            backlog: 4096,
            reusePort: true,
            tls: new ServerTls(
                certificate: new Certificate(
                    certFile: '/certs/server.crt',
                    keyFile: '/certs/server.key',
                ),
                alpnProtocols: ['http/1.1'],
            ),
            maxConnections: 4096,
        ),
    ]),
    handler: $router,
);

async(static function (Group $group) use ($server) {
    $server->start($group);
    awaitShutdownSignal();
    $server->stop();
});
