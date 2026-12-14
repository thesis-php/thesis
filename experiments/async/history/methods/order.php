<?php
declare(strict_types=1);
use Thesis\Async\{Group,Deferred};
use function Thesis\Async\{async,checkpoint,queue};
require __DIR__.'/common.php';
$events = [];
async(static function (Group $owner) use (&$events) {
    $gate = new Deferred();
    $owner->task(static function () use ($gate,&$events) {
        $gate->await();
        $events[]='resumed';
    });
    checkpoint();
    $events[]='before';
    queue(static function () use (&$events) { $events[]='queued'; });
    $gate->complete(1);
    $events[]='after';
});
emit(['events'=>$events]);
