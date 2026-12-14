<?php

declare(strict_types=1);

use Thesis\Async\{Group, Deferred};
use function Thesis\Async\{async, checkpoint};
use const Thesis\Async\Internal\TASKS;

require __DIR__ . '/common.php';
pin(1);
gc_disable();

async(static function (Group $owner) use ($count, $spawn) {
    $method = $spawn ? 'spawn' : 'task';
    $body = static fn() => null;
    $idle = new Deferred();
    $owner->daemon($idle->await(...));
    checkpoint();
    $base = memory_get_usage();
    $waves = [];
    for ($pass = 0; $pass <= 10; ++$pass) {
        $start = hrtime(true);
        for ($round = 0; $round < 100; ++$round) {
            for ($i = 0; $i < $count; ++$i) {
                $owner->$method($body);
            }
            checkpoint();
        }
        check(count(TASKS) === 2);
        $ns = (hrtime(true) - $start) / ($count * 100);
        $gc = collect();
        $waves[] = ['ns' => $ns, 'heap' => memory_get_usage() - $base, 'gc' => $gc];
    }
    emit(['waves' => $waves, 'delta' => $waves[10]['heap'] - $waves[1]['heap']]);
});
gc_collect_cycles();
check(count(TASKS) === 0);
