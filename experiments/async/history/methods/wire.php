<?php
declare(strict_types=1);

use Thesis\Async\Group;
use Thesis\Async\Internal\Task;
use Thesis\Http\Server;
use Thesis\Http\Server\{Config,Response};
use Thesis\Dispatcher;
use Thesis\Http\Server\Event\{ConnectionAccepted,ConnectionClosed,ConnectionHandlingFailed};
use function Thesis\Async\{async,delay,timeout};
use function Thesis\Net\connect;
use function Thesis\Time\{ms,sec};
use const Thesis\Async\Internal\TASKS;

require __DIR__.'/common.php';
foreach (['pipeline','headTimeout','stop','cancel','handlerFailure'] as $mode) {
    for ($i=0;$i<$count;++$i) {
        $trace = timeout(sec(5), static fn()=>async(static function(Group $root) use ($mode) {
            $events = [];
            $id=null;
            $error=new DomainException();
            $server = new Server(
                config:new Config(0,maxRequestsPerConnection:3,headTimeout:ms(150),idleTimeout:sec(2)),
                handler:static function () use (&$events,$mode,$error) {
                    $events[]='request';
                    if ($mode==='handlerFailure' && count($events)===3) {
                        throw $error;
                    }
                    return Response::text('ok');
                },
                dispatcher:new Dispatcher([
                    static function(ConnectionAccepted $e) use (&$events,&$id) {
                        $events[]='open';
                        $id=WeakReference::create(Task::current());
                    },
                    static function(ConnectionHandlingFailed $e) use (&$events,$error) {
                        check($error===$e->error);
                        $events[]='failed';
                    },
                    static function(ConnectionClosed $e) use (&$events,&$id) {
                        check($id->get()!==null && $id->get()===Task::current());
                        $events[]='close';
                    },
                ])
            );
            $server->start($root);
            $client=connect('127.0.0.1',$server->address->port);
            try {
                $get="GET / HTTP/1.1\r\nHost: localhost\r\n\r\n";
                $client->write($get);
                $data='';
                while (!str_ends_with($data,"\r\n\r\nok")) {
                    $chunk=$client->read(4096);
                    check($chunk!==null);
                    $data.=$chunk;
                }
                check(str_starts_with($data,'HTTP/1.1 200 OK'));
                delay(ms(5));
                gc_collect_cycles();
                if ($mode==='stop') {
                    $server->stop();
                } elseif ($mode==='cancel') {
                    $id->get()->cancel();
                } elseif ($mode==='handlerFailure') {
                    $client->write($get);
                } else {
                    $client->write('G');
                    if ($mode==='pipeline') {
                        delay(ms(5));
                        $client->write(substr($get,1).$get);
                    }
                }
                $rest='';
                while (($chunk=$client->read(4096))!==null) {
                    $rest.=$chunk;
                }
                check(match ($mode) {
                    'pipeline'=>substr_count($rest,'HTTP/1.1 200 OK')===2,
                    'headTimeout'=>str_starts_with($rest,'HTTP/1.1 408'),
                    'handlerFailure'=>str_starts_with($rest,'HTTP/1.1 500'),
                    default=>$rest==='',
                });
                delay(ms(1));
                return $events;
            } finally {
                $client->close();
                $server->stop();
            }
        }));
        check($trace===match ($mode) {
            'pipeline'=>['open','request','request','request','close'],
            'handlerFailure'=>['open','request','request','failed','close'],
            default=>['open','request','close'],
        });
        gc_collect_cycles();
        check(count(TASKS)===0);
    }
    emit(compact('mode','trace'));
}
