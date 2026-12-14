<?php
declare(strict_types=1);

use Thesis\Async\{Group, Deferred};
use function Thesis\Async\{async, checkpoint};

require __DIR__.'/common.php';
pin(1);
gc_disable();

async(static function (Group $owner) use ($count) {
    $end = new Deferred();
    for ($i = 0; $i < $count; ++$i) {
        $objects = [];
        for ($j = 0; $j < 32; ++$j) {
            $objects[] = new stdClass();
        }
        $owner->daemon(static function () use ($objects, $end) {
            $end->await();
            check(count($objects) === 32);
        });
    }
    unset($objects);
    checkpoint();
    $empty = static fn() => 7;
    $handles = [];
    gc_collect_cycles();
    gc_enable();
    $base = gc_status();
    $total = $worst = 0;
    $passes = [];
    for ($i = 0; $i < 512; ++$i) {
        $before = gc_status();
        $start = hrtime(true);
        for ($j = 0; $j < 128; ++$j) {
            $handles[] = $owner->task($empty);
        }
        checkpoint();
        $elapsed = (hrtime(true) - $start) / 1000;
        $after = gc_status();
        $total += $elapsed;
        $worst = max($elapsed, $worst);
        if ($after['runs'] > $before['runs']) {
            $passes[] = [
                'batch' => $i,
                'elapsed' => $elapsed,
                'threshold' => $before['threshold'],
                'gc' => ($after['collector_time'] - $before['collector_time']) * 1e6,
            ];
        }
    }
    gc_disable();
    $gc = ($after['collector_time'] - $base['collector_time']) * 1e6;
    $runs = $after['runs'] - $base['runs'];
    $cycles = $after['collected'] - $base['collected'];
    check($runs > 0 && count($handles) === 65536);
    $net = ($total - $gc) / count($handles);
    $maxGc = max(array_column($passes, 'gc'));
    emit(compact('total', 'worst', 'gc', 'maxGc', 'net', 'cycles', 'runs', 'passes'));
    foreach ($handles as $handle) {
        check($handle->await() === 7);
    }
    $end->complete(null);
});
gc_collect_cycles();
check(count(Thesis\Async\Internal\TASKS) === 0);
