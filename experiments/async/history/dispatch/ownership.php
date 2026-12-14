<?php
declare(strict_types=1);

use Thesis\Async\{Deferred, Group};
use Thesis\Async\Internal\Task;
use function Thesis\Async\{async, checkpoint, queue, shield};
use const Thesis\Async\Internal\TASKS;

require __DIR__.'/common.php';

// The first wake is still in the queue when throw() switches to a new wait.
function interruptReady(): void
{
    $saved = $set = null;
    async(static function (Group $owner) use (&$saved, &$set) {
        $one = new Deferred();
        $two = new Deferred();
        $worker = null;
        $trace = [];
        $saved = $owner->task(static function () use ($one, $two, &$worker, &$trace) {
            $worker = WeakReference::create(Fiber::getCurrent());
            try {
                $one->await();
                throw new LogicException('Lost interrupt');
            } catch (DomainException) {
                $trace[] = 'interrupted';
            }
            $trace[] = $two->await();
            return 7;
        });
        checkpoint();
        if (property_exists(Task::class, 'workers')) {
            $set = (new ReflectionProperty(Task::class, 'workers'))->getValue($saved);
            check($set->get() instanceof SplObjectStorage);
        }
        $one->complete(null);
        $worker->get()->throw(new DomainException());
        gc_collect_cycles();
        checkpoint();
        check($worker->get()?->isSuspended() && $trace === ['interrupted']);
        $two->complete('resumed');
        check($saved->await() === 7 && $trace === ['interrupted', 'resumed']);
        check($set === null || count($set->get()) === 0);
    });
    gc_collect_cycles();
    check($set?->get() === null && $saved->await() === 7);
}

// Escape both runUntil calls. No handle or producer keeps the parked stacks alive.
function escapeLoop(): void
{
    $first = new DomainException();
    $second = new RangeException();
    $finished = [];
    $set = null;
    try {
        async(static function (Group $owner) use ($first, $second, &$finished, &$set) {
            if (property_exists(Task::class, 'workers')) {
                $set = (new ReflectionProperty(Task::class, 'workers'))->getValue($owner);
            }
            for ($i = 0; $i < 8; ++$i) {
                $owner->daemon(static function () use ($i, &$finished) {
                    try {
                        (new Deferred())->await();
                    } finally {
                        shield(checkpoint(...));
                        $finished[] = $i;
                    }
                });
            }
            queue(static fn() => throw $first);
            queue(static fn() => throw $second);
            (new Deferred())->await();
        });
        throw new LogicException('Missed escape');
    } catch (RangeException $caught) {
        check($caught === $second);
    }
    gc_collect_cycles();
    check($set?->get() === null && $finished === [] && count(TASKS) === 9);
    for ($i = 0; $i < 6; ++$i) {
        checkpoint();
        gc_collect_cycles();
    }
    sort($finished);
    check($finished === range(0, 7) && count(TASKS) === 0);
}

for ($i = 0; $i < $count; ++$i) {
    interruptReady();
    escapeLoop();
}
emit(['result'=>'ok']);
