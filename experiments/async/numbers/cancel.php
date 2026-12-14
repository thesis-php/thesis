<?php

declare(strict_types=1);

use Thesis\Async\{Cancelled, Deferred, Group};
use function Thesis\Async\{async, checkpoint};

require __DIR__ . '/common.php';
pin(1);
gc_disable();

async(static function (Group $owner) use ($count) {
    $sends = $acks = $sum = $cleaned = 0;
    $body = static function () use (&$cleaned) {
        try {
            (new Deferred())->await();
        } catch (Cancelled) {
            ++$cleaned;
        }
    };
    for ($i = -5; $i < $count; ++$i) {
        for ($j = 0; $j < 64; ++$j) {
            $owner->daemon($body);
        }
        checkpoint();
        if ($i % 32 === 0) {
            gc_collect_cycles();
        }
        $start = hrtime(true);
        $owner->cancelChildren();
        $mid = hrtime(true);
        checkpoint();
        $end = hrtime(true);
        check($cleaned === ($i + 6) * 64);
        if ($i >= 0) {
            $sends += $mid - $start;
            $acks += $end - $mid;
            $sum += $end - $start;
        }
    }
    emit(['signal' => $sends / ($count * 64), 'cleanup' => $acks / ($count * 64), 'cancel' => $sum / ($count * 64)]);
});
