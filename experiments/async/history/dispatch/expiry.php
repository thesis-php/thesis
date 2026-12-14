<?php
declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Async\Internal\Task;
use Thesis\Http\Server;
use Thesis\Http\Server\{Config,Response};
use Thesis\Dispatcher;
use Thesis\Http\Server\Event\{ConnectionAccepted,ConnectionClosed};
use function Thesis\Async\{async,delay,timeout};
use function Thesis\Net\connect;
use function Thesis\Time\{ms,sec};
use const Thesis\Async\Internal\TASKS;
require __DIR__.'/common.php';
for ($round=0; $round<$count; ++$round) {
    $observed = timeout(sec(4),static fn()=>async(static function (Group $owner) {
        $events=[];
        $task=null;
        $server = new Server(
            config:new Config(0,idleTimeout:ms(150)),
            handler:static function () use (&$events) {
                $events[]='request';
                return Response::text('ok');
            },
            dispatcher:new Dispatcher([
                static function (ConnectionAccepted $event) use (&$events,&$task) {
                    $task = WeakReference::create(Task::current());
                    $events[]='accepted';
                },
                static function (ConnectionClosed $event) use (&$events,&$task) {
                    check($task->get() !== null && $task->get() === Task::current());
                    $events[]='closed';
                },
            ]),
        );
        $server->start($owner);
        $client = connect('127.0.0.1',$server->address->port);
        try {
            for ($i=0;$i<3;++$i) {
                $client->write("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");
                $response='';
                while (!str_ends_with($response,"\r\n\r\nok")) {
                    $bytes=$client->read(4096);
                    check($bytes!==null);
                    $response.=$bytes;
                }
                check(str_starts_with($response,'HTTP/1.1 200 OK'));
                gc_collect_cycles();
                delay(ms(5));
            }
            $start=hrtime(true);
            check($client->read(1)===null);
            $elapsed=(hrtime(true)-$start)/1e6;
            check($elapsed>80);
            return ['elapsedMs'=>$elapsed,'events'=>$events];
        } finally {
            $client->close();
            $server->stop();
        }
    }));
    check($observed['events']===['accepted','request','request','request','closed']);
    gc_collect_cycles();
    check(count(TASKS)===0);
    emit($observed);
}
