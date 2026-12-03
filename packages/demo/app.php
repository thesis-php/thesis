<?php

declare(strict_types=1);

use Thesis\AsyncX\Group;
use Thesis\Dispatcher;
use Thesis\Http\Request;
use Thesis\Http\Response;
use Thesis\Http\Server;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Route;
use Thesis\Http\Server\Router;
use Thesis\Http\Server\ServerLogger;
use Thesis\Http\Server\TcpEndpoint;
use Thesis\Logger;
use Thesis\Logger\Formatter\Console;
use Thesis\Logger\StreamHandler;
use Thesis\Net\Certificate;
use Thesis\Net\InetAddress;
use Thesis\Net\ServerTls;
use function Thesis\AsyncX\async;
use function Thesis\AsyncX\awaitShutdownSignal;
use function Thesis\AsyncX\delay;
use function Thesis\AsyncX\shield;
use function Thesis\exceptionally;
use function Thesis\Http\Server\routeParam;
use function Thesis\Io\stderr;
use function Thesis\Time\parseDuration;

if ((@include __DIR__ . '/vendor/autoload.php') === false) {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';
}

$index = exceptionally(static fn() => file_get_contents(__DIR__ . '/index.html'));

$server = new Server(
    config: new Config(endpoints: [
        new TcpEndpoint(new InetAddress('0.0.0.0', 18080)),
        new TcpEndpoint(
            address: new InetAddress('0.0.0.0', 18443),
            tls: new ServerTls(
                certificate: new Certificate(
                    certFile: __DIR__ . '/tls/localhost.crt',
                    keyFile: __DIR__ . '/tls/localhost.key',
                ),
                alpnProtocols: ['http/1.1'],
            ),
        ),
    ]),
    handler: new Router([
        Route::get('/', static fn() => Response::html($index)),
        Route::get('/wait/{duration?}', static function (Request $request) {
            $duration = routeParam($request, 'duration') ?? '0s';

            delay(parseDuration($duration));

            return new Response(body: "Waited for {$duration}\n");
        }),
        Route::get('/error', static fn() => throw new Exception('Demo handler failed.')),
    ]),
    dispatcher: new Dispatcher([
        new ServerLogger(
            logger: new Logger(new StreamHandler(stderr(), new Console())),
            accessLog: true,
        ),
    ]),
);

async(static function (Group $group) use ($server) {
    $server->start($group);
    awaitShutdownSignal();
    shield($server->stop(...));
});
