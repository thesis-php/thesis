<?php

declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Async\Trace\Studio\TraceStream;
use Thesis\Dispatcher;
use Thesis\Http\Response;
use Thesis\Http\Server;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Route;
use Thesis\Http\Server\Router;
use Thesis\Http\Server\ServerLogger;
use Thesis\Logger;
use Thesis\Logger\Formatter\Console;
use Thesis\Logger\StreamHandler;
use function Thesis\Async\async;
use function Thesis\Async\awaitShutdownSignal;
use function Thesis\Async\shield;
use function Thesis\exceptionally;
use function Thesis\Io\stderr;

if ((@include __DIR__ . '/vendor/autoload.php') === false) {
    require dirname(__DIR__, 4) . '/vendor/autoload.php';
}

require __DIR__ . '/TraceStream.php';

$file = $argv[1] ?? '';
$address = $argv[2] ?? '127.0.0.1:8080';

if ($address === '' || !is_file($file) || !is_readable($file)) {
    $script = $argv[0] ?? __FILE__;
    fwrite(STDERR, "Usage: php {$script} <trace.ndjson> [listen-address]\n");
    exit(1);
}

$indexHtml = exceptionally(static fn() => file_get_contents(dirname(__DIR__, 2) . '/resources/trace.html'));
$trace = new TraceStream($file);

$server = new Server(
    config: new Config($address),
    handler: new Router([
        Route::get('/', static fn() => Response::html($indexHtml)),
        Route::get('/events', static fn() => Response::eventStream($trace)),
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
