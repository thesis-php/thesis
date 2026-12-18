<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Test;
use Thesis\Dispatcher;
use Thesis\Http\Server\Event\RequestEnded;
use Thesis\Http\Server\Event\RequestStarted;
use Thesis\Http\Server\Stub\RecordingLogger;
use function Thesis\Time\ms;

#[Test]
final class ServerLogTest
{
    public function serverAndAccessLogsSubscribeIndependentlyAndOmitTheQuery(): void
    {
        $logger = new RecordingLogger();
        $serverLog = new Dispatcher([new ServerLog($logger)]);
        Assert::true($serverLog->listens(Event\ServerStarted::class));
        Assert::false($serverLog->listens(RequestStarted::class));
        Assert::false($serverLog->listens(RequestEnded::class));

        $dispatcher = new Dispatcher([new AccessLog($logger)]);
        Assert::false($dispatcher->listens(Event\ServerStarted::class));
        Assert::false($dispatcher->listens(Event\ConnectionHandlingFailed::class));
        $request = new Request('GET', '/users/42?token=secret');
        $dispatcher->dispatch(new RequestStarted($request));
        $dispatcher->dispatch(new RequestEnded(
            request: $request,
            status: 200,
            isResponseWritten: false,
            duration: ms(25),
        ));

        Assert::same($logger->records, [['debug', 'Received {method} {path}', [
            'request_id' => $request->id,
            'method' => 'GET',
            'path' => '/users/42',
        ]], ['info', '{method} {path}', [
            'request_id' => $request->id,
            'method' => 'GET',
            'path' => '/users/42',
            'status' => 200,
            'response_written' => false,
            'duration_ms' => 25.0,
        ]]]);
    }
}
