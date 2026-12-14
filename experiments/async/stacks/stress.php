<?php

declare(strict_types=1);

use Thesis\Async\Cancelled;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\StreamWatcher;
use Thesis\Async\TaskCancelled;
use function Thesis\Async\async;
use function Thesis\Async\checkpoint;
use function Thesis\Async\queue;
use function Thesis\Async\randomizeSchedule;
use function Thesis\Async\shield;
use const Thesis\Async\Internal\LOOP;

require __DIR__ . '/common.php';

function stale(): void
{
    async(static function () {
        $worker = WeakReference::create(Fiber::getCurrent());
        queue(static function () use ($worker) {
            $worker->get()->throw(new DomainException());
        });
        try {
            checkpoint();
            throw new LogicException('Missed interruption');
        } catch (DomainException) {
            $tick = LOOP->tickId;
            gc_collect_cycles();
            checkpoint();
            check(LOOP->tickId === str_increment($tick));
        }
    });
}

function ioRace(): void
{
    [$in, $out] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    $watch = new StreamWatcher($in, true);
    stream_set_blocking($in, false);
    check(fwrite($out, 'a') === 1);
    $progress = 0;
    async(static function (Group $owner) use ($watch, &$progress) {
        $ready = new Deferred();
        for ($i = 0; $i < 6; ++$i) {
            $owner->daemon(static function () use ($watch, &$progress, $ready) {
                try {
                    $ready->await();
                    $watch->readable();
                } catch (Cancelled) {
                } finally {
                    shield(checkpoint(...));
                    ++$progress;
                }
            });
        }
        checkpoint();
        $ready->complete(null);
        checkpoint();
        gc_collect_cycles();
        $watch->close();
        $watch->close();
        $owner->cancelChildren();
        $owner->cancelChildren();
    });
    check($progress === 6);
    fclose($in);
    fclose($out);
}

function abandoned(): void
{
    $ref = null;
    async(static function (Group $group) use (&$ref) {
        $task = $group->task(static function () {
            try {
                checkpoint();
            } finally {
                shield(checkpoint(...));
            }
        });
        $ref = WeakReference::create($task);
        checkpoint();
        $task->cancel();
        try {
            $task->await();
            throw new LogicException('Missed cancellation');
        } catch (TaskCancelled) {
        }
    });
    gc_collect_cycles();
    check($ref->get() === null);
}

for ($i = 1; $i <= $count; ++$i) {
    stale();
    abandoned();
    randomizeSchedule(ioRace(...), $i);
}
checkpoint();
gc_collect_cycles();
foreach ([
    Thesis\Async\Internal\Loop::class => ['sleepers', 'tickets'],
    Thesis\Async\Internal\Loop\Streams::class => ['persistent'],
    Thesis\Async\Internal\Task::class => ['owners', 'ordinary', 'services', 'jobs', 'bodies', 'stranded'],
            Thesis\Async\Internal\Children::class => ['owners', 'live', 'ordinary', 'services'],
    Thesis\Async\Internal\Suspension::class => ['loopFibers'],
] as $class => $properties) {
    foreach ($properties as $key) {
        if (property_exists($class, $key)) {
            check(new ReflectionProperty($class, $key)->getValue() === []);
        }
    }
}
emit(['result' => 'ok']);
