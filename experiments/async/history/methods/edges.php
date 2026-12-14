<?php
declare(strict_types=1);

use Thesis\Async\{Cancelled, Deferred, Group, StreamWatcher};
use Thesis\Async\Internal\{Suspension, Task};
use Thesis\Io\ConcurrentRead;
use Thesis\Net\Socket;
use function Thesis\Async\{async,checkpoint,queue,shield};
use const Thesis\Async\Internal\TASKS;

require __DIR__.'/common.php';

function escape(): void
{
    $finished = [];
    $first = new DomainException();
    $second = new RangeException();
    [$in,$out]=stream_socket_pair(STREAM_PF_UNIX,STREAM_SOCK_STREAM,0);
    $watch = new StreamWatcher($in, true);
    try {
        async(static function(Group $root) use ($watch,&$finished,$first,$second) {
            for ($i=0;$i<8;++$i) {
                $read = new stdClass();
                $root->daemon(static function() use ($watch,$read,$i,&$finished) {
                    if (!isset($read->wait)) {
                        Task::current()->park($read->wait=$watch->beginRead());
                        return;
                    }
                    try {
                        $watch->finishRead($read->wait);
                        throw new LogicException('Expected cancellation');
                    } catch (Cancelled $error) {
                        shield(checkpoint(...));
                        $finished[]=$i;
                        throw $error;
                    }
                });
            }
            queue(static fn()=>throw $first);
            queue(static fn()=>throw $second);
            (new Deferred())->await();
        });
        throw new LogicException('Expected loop failure');
    } catch (RangeException $e) {
        check($second===$e);
    }
    gc_collect_cycles();
    for ($i=0;$i<8;++$i) {
        checkpoint();
        gc_collect_cycles();
    }
    sort($finished);
    check($finished===range(0,7) && count(TASKS)===0);
    $watch->close();
    fclose($in);fclose($out);
}

function rearm(): void
{
    $server=stream_socket_server('tcp://127.0.0.1:0');
    $peer=stream_socket_client('tcp://'.stream_socket_get_name($server,false));
    $socket=Socket::create(stream_socket_accept($server),false);
    fclose($server);
    try {
        async(static function(Group $group) use ($peer,$socket) {
            $wait=null;
            $attempts=0;
            $reader=$group->task(static function() use ($socket,&$wait,&$attempts) {
                check(++$attempts<=3);
                $data=$socket->readOrPark(1,$wait);
                if ($data instanceof Suspension) {
                    Task::current()->park($wait=$data);
                    return null;
                }
                return $data;
            });
            checkpoint();
            check($attempts===1);
            $stale=$wait;
            check($stale->wake()); // Poll may report readiness even when no byte remains.
            checkpoint();
            check($attempts===2 && !$stale->wake() && $stale!==$wait);
            foreach (['tryRead','read'] as $name) {
                try {
                    $socket->$name(1);
                    throw new LogicException('Read overlapped');
                } catch (ConcurrentRead) {
                }
            }
            gc_collect_cycles();
            check(fwrite($peer,'xy')===2);
            check($reader->await()==='x' && $attempts===3);
            check($socket->read(1)==='y');
        });
    } finally {
        $socket->close();
        fclose($peer);
    }
}

for ($i=0;$i<$count;++$i) {
    escape();
    rearm();
    check(count(TASKS)===0);
}
emit(['result'=>'ok']);
