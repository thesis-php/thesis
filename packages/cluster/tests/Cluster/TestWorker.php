<?php

declare(strict_types=1);

namespace Thesis\Cluster;

use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Http\Server;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Config\AcceptorEndpoint;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;
use function Thesis\Async\async;
use function Thesis\Async\delay;
use function Thesis\Time\sec;

final class TestWorker
{
    public static function run(string $mode): void
    {
        async(static function (Group $group) use ($mode) {
            $worker = Worker::connect();

            if ($mode === 'fail' && $worker->index === 1) {
                return;
            }

            if ($mode === 'stall') {
                delay(sec(30));
            }

            /** @var Deferred<null> */
            $quit = new Deferred();
            $endpoint = new AcceptorEndpoint($worker->listen(...), maxConnections: 2);
            $server = new Server(
                config: new Config($endpoint),
                handler: static function (Request $request) use ($worker, $quit) {
                    if ($request->uri->getRawPath() === '/exit') {
                        $quit->complete(null);
                    }

                    return Response::text((string) $worker->index);
                },
            );

            $server->start($group);
            $worker->ready();

            if ($mode === 'exit' && $worker->index === 0) {
                $quit->await();
            } else {
                $worker->awaitStop();
            }
            $server->stop();
        });
    }
}
