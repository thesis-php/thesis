<?php

declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Dispatcher;
use Thesis\Http\Server;
use Thesis\Http\Server\AccessLog;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Config\TcpEndpoint;
use Thesis\Http\Server\Context;
use Thesis\Http\Server\Log;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;
use Thesis\Http\Server\Router;
use Thesis\Http\Server\Router\Route;
use Thesis\Http\Server\StaticFiles;
use Thesis\Logger;
use Thesis\Logger\Formatter\Console;
use Thesis\Logger\StreamHandler;
use Thesis\Net\Certificate;
use Thesis\Net\InetAddress;
use Thesis\Net\ServerTls;
use function Thesis\Async\async;
use function Thesis\Async\awaitShutdownSignal;
use function Thesis\Async\delay;
use function Thesis\Async\shield;
use function Thesis\Async\Trace\startTracing;
use function Thesis\Io\stderr;
use function Thesis\Time\parseDuration;
use const Thesis\Http\Server\Router\ROUTE_MATCH;

if ((@include __DIR__ . '/vendor/autoload.php') === false) {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';
}

$logger = new Logger(new StreamHandler(stderr(), new Console()));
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
        new StaticFiles(__DIR__ . '/public')->mount('/'),
        Route::get('/wait/{duration?}', static function (Request $request, Context $context) {
            $duration = $context->get(ROUTE_MATCH)?->param('duration') ?? '0s';

            delay(parseDuration($duration));

            return new Response(body: "Waited for {$duration}\n");
        }),
        Route::get('/error', static fn() => throw new Exception('Demo handler failed.')),
    ]),
    dispatcher: new Dispatcher([new Log($logger), new AccessLog($logger)]),
);

startTracing();

async(static function (Group $group) use ($server) {
    $server->start($group);

    awaitShutdownSignal();

    shield($server->stop(...));
});
