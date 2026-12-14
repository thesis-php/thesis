<?php

declare(strict_types=1);

use Thesis\Async\{Cancelled, Deferred, Group, ScopedValue, TaskCancelled};
use Thesis\Async\Event\{TaskCreated, TaskEnded, TaskEvent};
use Thesis\Async\Internal\Task;
use Thesis\Dispatcher;
use function Thesis\Async\{async, checkpoint, delay, observe, queue, randomizeSchedule, remaining, shield, suppressed, timeoutOr, virtualTime};
use function Thesis\Time\sec;
use const Thesis\Async\Internal\TASKS;

require __DIR__ . '/common.php';

function raises(Closure $operation): Throwable
{
    try {
        $operation();
    } catch (Throwable $e) {
        return $e;
    }
    throw new LogicException('Expected an exception');
}

function clearState(): void
{
    gc_collect_cycles();
    check(count(TASKS) === 0);
    foreach (['stranded', 'owners', 'ordinary', 'services', 'jobs', 'bodies'] as $name) {
        if (property_exists(Task::class, $name)) {
            check((new ReflectionProperty(Task::class, $name))->getValue() === []);
        }
    }
    if (property_exists(Task::class, 'home')) {
        check((new ReflectionProperty(Task::class, 'home'))->getValue() === null);
    }
}

function suite(): void
{
    $ran = 0;
    $ref = null;
    async(static function (Group $g) use (&$ran, &$ref) {
        $g->spawn(static function () use (&$ran, &$ref) {
            check(func_num_args() === 0);
            checkpoint();
            gc_collect_cycles();
            $handle = Task::current();
            check($handle === Task::current() && !$handle->isDone);
            $ref = WeakReference::create($handle);
            $handle->task(static function () use (&$ran) {
                checkpoint();
                ++$ran;
            });
            async(static function () use (&$ran) {
                ++$ran;
            });
        });
        $g->daemon(static function () use (&$ran) {
            try {
                (new Deferred())->await();
            } finally {
                check($ran === 2);
                shield(checkpoint(...));
                ++$ran;
            }
        });
    });
    clearState();
    check($ran === 3 && $ref->get() === null);

    $boom = new DomainException('failure');
    $error = raises(static fn() => async(static function (Group $g) use ($boom) {
        $g->spawn(static fn() => throw $boom);
        (new Deferred())->await();
    }));
    check($error === $boom);

    $events = new ArrayObject();
    $error = raises(static fn() => async(static function (Group $g) use ($events) {
        $g->spawn(static function () use ($events) {
            try {
                checkpoint();
                $events[] = 'missed';
            } finally {
                shield(checkpoint(...));
                $events[] = 'cleanup';
            }
        });
        checkpoint();
        $g->spawn(static function () use ($events) { $events[] = 'ran'; });
        $g->cancelChildren();
        $g->cancelChildren();
    }));
    check($error instanceof TaskCancelled && $events->getArrayCopy() === ['cleanup']);

    $value = new ScopedValue();
    async(static function (Group $g) use ($value, $events) {
        $value->with('inherited', static fn() => $g->spawn(static function () use ($value, $events) {
            checkpoint();
            $events[] = $value->get();
        }));
    });
    check($events[1] === 'inherited');

    $expired = virtualTime(static fn() => async(static fn() =>
        timeoutOr(sec(2), static function (Group $g) use ($events) {
            $g->spawn(static function () use ($events) {
                check(remaining() == sec(2));
                try {
                    delay(sec(5));
                } finally {
                    shield(static function () use ($events) {
                        check(remaining() === null);
                        checkpoint();
                        $events[] = 'deadline cleanup';
                    });
                }
            });
        }, 'deadline')
    ));
    check($expired === 'deadline' && $events[2] === 'deadline cleanup');

    $error = raises(static fn() => async(static function (Group $g) use ($boom) {
        $g->spawn(new readonly class($boom) {
            public function __construct(private Throwable $boom) {}
            public function __invoke(): void {}
            public function __destruct()
            {
                checkpoint();
                throw $this->boom;
            }
        });
    }));
    check($error === $boom);

    $trace = [];
    observe(new Dispatcher([static function (TaskEvent $event) use (&$trace) {
        if ($event instanceof TaskCreated && $event->label === 'void') {
            $trace['child'] = $event->taskId;
            $trace['parent'] = $event->parent;
        }
        if ($event instanceof TaskEnded) {
            $trace['ends'][] = $event->taskId;
        }
    }]), static fn() => async(static fn(Group $g) => $g->spawn(checkpoint(...), 'void')));
    check($trace['ends'] === [$trace['child'], $trace['parent']]);

    $foreign = new Fiber(static fn() => async(static fn(Group $g) => $g->spawn(checkpoint(...))));
    $foreign->start();
    for ($i = 0; !$foreign->isTerminated() && $i < 10; ++$i) {
        checkpoint();
    }
    check($foreign->isTerminated());

    async(static function (Group $g) {
        $g->spawn(static function () {
            $worker = WeakReference::create(Fiber::getCurrent());
            queue(static fn() => $worker->get()->throw(new DomainException()));
            try {
                checkpoint();
                check(false);
            } catch (DomainException) {
                $tick = Thesis\Async\Internal\LOOP->tickId;
                gc_collect_cycles();
                checkpoint();
                check(Thesis\Async\Internal\LOOP->tickId === str_increment($tick));
            }
        });
    });

    $second = new DomainException('second');
    $escaped = raises(static fn() => async(static function (Group $g) use ($events, $second) {
        $g->spawn(static function () use ($events, $second) {
            queue(static fn() => throw new DomainException('first'));
            try {
                checkpoint();
            } finally {
                queue(static fn() => throw $second);
                shield(checkpoint(...));
                $events[] = 'detached';
            }
        });
    }));
    check($escaped === $second && count($events) === 3);
    gc_collect_cycles();
    checkpoint();
    check($events[3] === 'detached');
    clearState();
}

suite();
for ($seed = 1; $seed <= $count; ++$seed) {
    $counter = new ArrayObject([0, 0]);
    randomizeSchedule(static fn() => async(static function (Group $g) use ($counter) {
        for ($i = 0; $i < 20; ++$i) {
            $g->spawn(static function () use ($counter) {
                $counter[0] = $counter[0] + 1;
                try {
                    checkpoint();
                    shield(checkpoint(...));
                } finally {
                    shield(checkpoint(...));
                    $counter[1] = $counter[1] + 1;
                }
            });
        }
        checkpoint();
        gc_collect_cycles();
    }), $seed);
    check($counter->getArrayCopy() === [20, 20]);
    clearState();
}
emit(['result' => 'ok']);
