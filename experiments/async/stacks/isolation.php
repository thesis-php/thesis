<?php
declare(strict_types=1);

use Thesis\Async\{Deferred, Group};
use function Thesis\Async\{async, checkpoint};

require __DIR__.'/common.php';
pin(1);
gc_disable();

function payload(int $width): array
{
    $items = [];
    for ($i = 0; $i < $width; ++$i) {
        $items[] = new stdClass();
    }
    return $items;
}

async(static function (Group $owner) use ($count, $argv) {
    $width = (int) $argv[3];
    $end = new Deferred();
    $next = new Deferred();
    $steps = 0;
    $probe = new RuntimeException();
    collect();
    $base = memory_get_usage();
    $owner->daemon(static function () use (&$next, &$steps) {
        while (true) {
            $next->await();
            ++$steps;
            $next = new Deferred();
        }
    });
    for ($i = 0; $i < $count; ++$i) {
        $objects = payload($width);
        $owner->daemon(static function () use ($objects, $end) {
            $end->await();
            check(is_array($objects));
        });
        unset($objects);
    }
    checkpoint();
    $bytes = (memory_get_usage() - $base) / $count;
    $initial = collect();
    for ($i = 0; $i < 6; ++$i) {
        collect();
        $owner->isCancellation($probe);
        $touch = collect();
        $next->complete(null);
        $ready = collect();
        checkpoint();
        $rotated = collect();
        check($steps === $i + 1);
        $owner->task(static fn() => null);
        $created = collect();
        checkpoint();
        $finished = collect();
        emit(compact('i', 'width', 'bytes', 'initial', 'touch', 'ready', 'rotated', 'created', 'finished'));
    }
    $end->complete(null);
    $burst = collect();
    $owner->isCancellation($probe);
    $queued = collect();
    checkpoint();
    $drain = collect();
    emit(['phase' => 'burst'] + compact('width', 'burst', 'queued', 'drain'));
});
gc_collect_cycles();
check(count(Thesis\Async\Internal\TASKS) === 0);
