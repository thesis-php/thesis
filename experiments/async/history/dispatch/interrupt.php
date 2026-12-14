<?php
declare(strict_types=1);
use Thesis\Async\{Group,Deferred};
use function Thesis\Async\{async,checkpoint,queue};
require __DIR__.'/common.php';
$events = [];
async(static function (Group $owner) use (&$events) {
    $worker = null;
    $owner->task(static function () use (&$worker,&$events) {
        $worker = WeakReference::create(Fiber::getCurrent());
        try {
            (new Deferred())->await();
        } catch (DomainException) {
            $events[]='caught';
        }
    });
    checkpoint();
    queue(static function () use ($worker,&$events) {
        $events[]='enter';
        $worker->get()->throw(new DomainException());
        $events[]='leave';
    });
    $owner->task(static function () use (&$events) { $events[]='next'; });
    checkpoint();
});
emit(['events'=>$events]);
