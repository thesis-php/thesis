<?php
declare(strict_types=1);

use Thesis\Async\{Group, Deferred};
use function Thesis\Async\{async, checkpoint};

require __DIR__.'/common.php';
pin(1);
gc_disable();
$width = (int) $argv[3];

async(static function (Group $owner) use ($count, $width) {
    $gate = new Deferred();
    $wait = $gate->await(...);
    $make = static function (Group $branch) use ($wait, $width) {
        for ($i = 0; $i < $width; ++$i) {
            $branch->task($wait);
        }
    };
    $parents = intdiv($count, $width);
    collect();
    $base = memory_get_usage();
    for ($i = 0; $i < $parents; ++$i) {
        $owner->task($make);
    }
    checkpoint();
    $queued = memory_get_usage() - $base;
    checkpoint();
    check(count(Thesis\Async\Internal\TASKS) === $count + 1);
    $heap = memory_get_usage() - $base;
    $pass = collect();
    emit(compact('width', 'parents', 'queued', 'heap', 'pass'));
    $gate->complete(null);
});
check(count(Thesis\Async\Internal\TASKS) === 0);
