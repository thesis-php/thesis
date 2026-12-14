<?php
declare(strict_types=1);

use Thesis\Async\{Cancelled, Deferred, Group, ScopedValue, StreamWatcher, TaskCancelled};
use Thesis\Async\Internal\{Steps, Task};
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
        $body = static function (Group $self) use ($scope,$in,$watch,&$first,&$when,$gate) {
            $first = WeakReference::create(Fiber::getCurrent());
            $self->task(static function () use (&$when,&$first,$gate) {
                check(Fiber::getCurrent() === $first->get());
                $when[]='child';
                $gate->await();
            });
            for ($i=0;$i<2;++$i) {
                check(Task::current() === $self && $scope->get()==='inside');
                check(yield from $watch->readStep());
                check(stream_socket_recvfrom($in, 1) === 'x');
                check(Task::current() === $self && $scope->get()==='inside');
                if ($i===0) {
                    check($first->get() !== Fiber::getCurrent());
                }
                $when[]='read';
            }
            return 71;
        };
        $handle = $scope->with('inside', static fn() => $owner->task(static fn(Group $self) => new Steps($body($self))));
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
        $body = static function () use ($watch,&$done) {
            try {
                $read = yield from $watch->readStep();
                check(!$read);
                $done[]='closed';
            } catch (Cancelled $e) {
                $done[]='cancelled';
                throw $e;
            } finally {
                shield(checkpoint(...));
                $done[]='cleanup';
            }
        };
        $h = $owner->daemon(static fn()=>new Steps($body()));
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
    $body = static function () use ($watch,&$cleaned) {
        try {
            yield from $watch->readStep();
            throw new LogicException('spurious wake');
        } finally {
            shield(checkpoint(...));
            $cleaned = true;
        }
    };
    $result = virtualTime(static fn()=>timeoutOr(sec(2),static fn()=>new Steps($body()),'expired'));
    check($result==='expired' && $cleaned);
    $watch->close();fclose($in);fclose($out);
}

function failure(): void
{
    [$in,$out,$watch]=pair();
    $problem = new DomainException();
    try {
        async(static function (Group $owner) use ($out,$watch,$problem) {
            $body=static function () use ($problem,$watch) {
                yield from $watch->readStep();
                throw $problem;
            };
            $owner->task(static fn()=>new Steps($body()));
            check(fwrite($out,'x')===1);
            (new Deferred())->await();
        });
        throw new LogicException('lost failure');
    } catch (DomainException $e) {
        check($e===$problem);
    }
    $watch->close();fclose($in);fclose($out);
}
for ($i=0;$i<$count;++$i) {
    reuse();
    stop($i%3);
    expiry();
    failure();
    gc_collect_cycles();
    check(count(TASKS)===0);
}
emit(['result'=>'ok']);
