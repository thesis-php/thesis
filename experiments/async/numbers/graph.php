<?php

declare(strict_types=1);

use Thesis\Async\Deferred;
use Thesis\Async\Group;
use function Thesis\Async\async;
use function Thesis\Async\checkpoint;
use function Thesis\Async\delay;
use function Thesis\Time\sec;
use const Thesis\Async\Internal\TASKS;

require __DIR__ . '/common.php';
pin(1);
gc_disable();

final class Box
{
    public function __construct(public readonly object $owner) {}

    public function touch(): void {}
}

async(static function (Group $owner) use ($count, $argv) {
    $kind = $argv[3];
    $box = new Box($owner);
    $body = $kind === 'timer' ? static fn() => delay(sec(300)) : static fn() => new Deferred()->await();
    for ($i = 0; $i < $count; ++$i) {
        $owner->daemon($body);
    }
    checkpoint();
    $parked = collect();
    for ($i = 0; $i < 4; ++$i) {
        $clean = collect();
        $start = hrtime(true);
        $box->touch();
        $touchNs = hrtime(true) - $start;
        $method = collect();
        $copy = TASKS;
        unset($copy);
        $map = collect();
        $owner->task(static fn() => null);
        $spawn = collect();
        checkpoint();
        $finish = collect();
        emit(compact('kind', 'i', 'parked', 'clean', 'touchNs', 'method', 'map', 'spawn', 'finish'));
    }

    $owner->cancelChildren();
});
gc_collect_cycles();
check(count(TASKS) === 0);
