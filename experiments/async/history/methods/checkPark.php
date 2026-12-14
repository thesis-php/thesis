<?php
declare(strict_types=1);

use Thesis\Async\{Cancelled, Deferred, Group, ScopedValue, StreamWatcher, TaskCancelled};
use Thesis\Async\Internal\{Suspension, Task};
use const Thesis\Async\Internal\TASKS;
use function Thesis\Async\{async, checkpoint, shield, virtualTime, timeoutOr};
use function Thesis\Time\sec;

require __DIR__.'/common.php';
function pair(): array
{
    [$in,$out] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    stream_set_blocking($in, false);
    stream_set_read_buffer($in, 0);
    return [$in, $out, new StreamWatcher($in, true)];
}

function reuse(): void
{
    [$in,$out,$watch] = pair();
    $scope = new ScopedValue('outside');
    $first = null;
    $when = [];
    async(static function (Group $owner) use ($scope,$in,$out,$watch,&$first,&$when) {
        $gate = new Deferred();
        $pending = $old = null;
        $reads = 0;
        $body = static function (Group $self) use ($scope,$in,$watch,&$first,&$when,$gate,&$pending,&$old,&$reads) {
            check(Task::current() === $self && $scope->get()==='inside');
            if ($pending === null) {
                $first = WeakReference::create(Fiber::getCurrent());
                $self->task(static function () use (&$when,&$first,$gate) {
                    check(Fiber::getCurrent() === $first->get());
                    $when[]='child';
                    $gate->await();
                });
            } else {
                $watch->finishRead($pending);
                check(stream_socket_recvfrom($in,1)==='x');
                if ($reads === 0) {
                    check($first->get() !== Fiber::getCurrent());
                } else {
                    check(!$old->wake());
                }
                $when[]='read';
                if (++$reads === 2) {
                    return 71;
                }
                $old=$pending;
            }
            $pending=$watch->beginRead();
            $self->park($pending);
        };
        $handle = $scope->with('inside', static fn() => $owner->task($body));
        checkpoint();
        checkpoint();
        gc_collect_cycles();
        check(!$handle->isDone && $scope->get()==='outside');
        check(fwrite($out, 'xx')===2);
        for ($round=0;count($when)<3 && $round<20;++$round) {
            checkpoint();
        }
        check(count($when)===3 && !$handle->isDone);
        $gate->complete(null);
        check($handle->await()===71);
    });
    check($when===['child','read','read']);
    $watch->close();
    fclose($in);fclose($out);
}

function stop(int $mode): void
{
    [$in,$out,$watch] = pair();
    $done = [];
    async(static function (Group $owner) use ($watch,$out,$mode,&$done) {
        $wait = null;
        $body = static function () use ($watch,&$done,&$wait) {
            if ($wait===null) {
                Task::current()->park($wait=$watch->beginRead());
                return;
            }
            try {
                $watch->finishRead($wait);
                check($watch->isClosed);
                $done[]='closed';
            } catch (Cancelled $e) {
                $done[]='cancelled';
                throw $e;
            } finally {
                shield(checkpoint(...));
                $done[]='cleanup';
            }
        };
        $h = $owner->daemon($body);
        checkpoint();
        gc_collect_cycles();
        if ($mode===1) {
            check(fwrite($out,'x')===1);
            checkpoint(); // poll puts the task after the pending checkpoint
        }
        if ($mode===2) {
            $watch->close();
        } else {
            $h->cancel();
            $h->cancel();
        }
        $watch->close();
        try {
            $h->await();
            check($mode===2);
        } catch (TaskCancelled) {
            check($mode!==2);
        }
        checkpoint();
    });
    check($done === [$mode===2?'closed':'cancelled', 'cleanup']);
    fclose($in);fclose($out);
}

function expiry(): void
{
    [$in,$out,$watch] = pair();
    $cleaned=false;
    $wait = null;
    $body = static function () use ($watch,&$cleaned,&$wait) {
        if ($wait===null) {
            Task::current()->park($wait=$watch->beginRead());
            return;
        }
        try {
            $watch->finishRead($wait);
            throw new LogicException('spurious wake');
        } finally {
            shield(checkpoint(...));
            $cleaned = true;
        }
    };
    $result = virtualTime(static fn()=>timeoutOr(sec(2),$body,'expired'));
    check($result==='expired' && $cleaned);
    $watch->close();fclose($in);fclose($out);
}

function failure(): void
{
    [$in,$out,$watch]=pair();
    $problem = new DomainException();
    try {
        async(static function (Group $owner) use ($out,$watch,$problem) {
            $wait=null;
            $body=static function () use ($problem,$watch,&$wait) {
                if ($wait===null) {
                    Task::current()->park($wait=$watch->beginRead());
                    return;
                }
                $watch->finishRead($wait);
                throw $problem;
            };
            $owner->task($body);
            check(fwrite($out,'x')===1);
            (new Deferred())->await();
        });
        throw new LogicException('lost failure');
    } catch (DomainException $e) {
        check($e===$problem);
    }
    $watch->close();fclose($in);fclose($out);
}
function earlyWake(): void
{
    $calls=0;
    async(static function () use (&$calls) {
        if (++$calls===1) {
            $wait=new Suspension();
            check($wait->wake());
            Task::current()->park($wait);
            return;
        }
        check($calls===2);
    });
    check($calls===2);
}

for ($i=0;$i<$count;++$i) {
    earlyWake();
    reuse();
    stop($i%3);
    expiry();
    failure();
    gc_collect_cycles();
    check(count(TASKS)===0);
}
emit(['result'=>'ok']);
