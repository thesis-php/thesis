<?php

declare(strict_types=1);

use Thesis\Async\Group;
use function Thesis\Async\async;
use function Thesis\Async\checkpoint;

require __DIR__ . '/common.php';
pin(1);
gc_disable();

function operation(string $which, int $rounds): array
{
    $width = 64;
    $empty = static fn() => null;
    $run = static function (?Group $group = null) use ($width, $rounds, $empty, $which) {
        $method = $GLOBALS['spawn'] ? 'spawn' : 'task';
        $workers = [];
        $queue = new SplQueue();
        for ($i = 0; $i < $width; ++$i) {
            if ($which === 'task') {
                $group->$method($empty);
            } else {
                $workers[] = $worker = new Fiber(static function () {
                    while (true) {
                        $job = Fiber::suspend();
                        $job();
                        unset($job);
                    }
                });
                $worker->start();
            }
        }
        if ($which === 'task') {
            checkpoint();
        }
        $enqueue = $complete = 0;
        for ($round = 0; $round < $rounds; ++$round) {
            $start = hrtime(true);
            if ($which === 'task') {
                for ($i = 0; $i < $width; ++$i) {
                    $group->$method($empty);
                }
            } else {
                for ($i = 0; $i < $width; ++$i) {
                    $queue->enqueue($empty);
                }
            }
            $between = hrtime(true);
            if ($which === 'task') {
                checkpoint();
            } else {
                foreach ($workers as $worker) {
                    $worker->resume($queue->dequeue());
                }
            }
            $end = hrtime(true);
            $enqueue += $between - $start;
            $complete += $end - $between;
        }
        $total = $rounds * $width;

        return ['enqueue' => $enqueue / $total, 'complete' => $complete / $total, 'sum' => ($enqueue + $complete) / $total];
    };

    return $which === 'task' ? async($run) : $run();
}

$which = $raw ? 'pool' : 'task';
operation($which, 100);
emit(operation($which, $count));
