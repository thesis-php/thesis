<?php

declare(strict_types=1);

use Thesis\Async\{Group, StreamWatcher};
use Thesis\Async\Internal\Task;
use function Thesis\Async\{async, checkpoint, randomizeSchedule, shield};
use const Thesis\Async\Internal\TASKS;

require __DIR__ . '/common.php';

for ($seed = 1; $seed <= $count; ++$seed) {
    [$in, $out] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    $watcher = new StreamWatcher($in, true);
    $refs = [];
    $done = [];
    $method = $seed % 2 && method_exists(Task::class, 'spawn') ? 'spawn' : 'task';
    $close = $seed % 3 === 0;
    $readers = $seed % 4 === 1 ? 1 : 5;
    randomizeSchedule(static function () use ($arm, $method, $watcher, $out, &$refs, &$done, $close, $readers) {
        async(static function (Group $owner) use ($arm, $method, $watcher, $out, &$refs, &$done, $close, $readers) {
            for ($i = 0; $i < $readers; ++$i) {
                $owner->$method(static function () use ($arm, $watcher, &$refs, &$done, $i, $close) {
                    $refs[] = WeakReference::create(Fiber::getCurrent());
                    $ok = require __DIR__ . "/$arm/packages/async/tests/fixtures/readable.inc";
                    check($ok === !$close);
                    $done[] = WeakReference::create(Task::current());
                    shield(checkpoint(...));
                });
            }
            $owner->task(static function () use ($watcher, $out, &$refs, $close, $readers) {
                checkpoint();
                gc_collect_cycles();
                check(count($refs) === $readers);
                foreach ($refs as $ref) {
                    check($ref->get()?->isSuspended() === true);
                }
                if ($close) {
                    $watcher->close();
                    $watcher->close();
                } else {
                    check(fwrite($out, 'x') === 1);
                }
            });
        });
    }, $seed);
    $watcher->close();
    fclose($in);
    fclose($out);
    gc_collect_cycles();
    check(count($done) === $readers && count(TASKS) === 0);
    foreach ($done as $ref) {
        check($ref->get() === null);
    }
}
emit(['result' => 'ok']);
