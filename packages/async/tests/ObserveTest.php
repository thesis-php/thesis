<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Test;
use Thesis\Dispatcher;
use function Thesis\Time\sec;

#[Test]
final class ObserveTest
{
    public function detachingTwiceNotifiesOnlyOnce(): void
    {
        $calls = 0;
        $detach = attachObserver(new Dispatcher([
            static function (Event\ObserverDetached $event) use (&$calls) {
                ++$calls;
            },
        ]));
        $detach();
        $detach();

        Assert::same($calls, 1);
    }

    public function tracesAJoinAndTheFinalOutcome(): void
    {
        $events = [];
        $record = static function (Event\TaskEvent|Event\ObserverDetached $event) use (&$events) {
            $events[] = $event::class;

            if ($event instanceof Event\TaskCreated) {
                Assert::same($event->location?->file, __FILE__);
                Assert::false($event->isDaemon);
                Assert::same([$event->taskId, $event->parent], $event->label === 'root' ? [1, null] : [2, 1]);
            }

            if ($event instanceof Event\TaskSuspended) {
                Assert::same($event->callSite?->location->file, __FILE__);
                Assert::same($event->target, 2);
            }
        };
        $dispatcher = new Dispatcher([$record]);

        $body = static fn(Group $group) => $group->task(static fn() => 42, label: 'child')->await();
        $value = observe($dispatcher, static fn(): int => async($body, label: 'root'));

        Assert::same($value, 42);
        Assert::same($events, [
            Event\TaskCreated::class,
            Event\TaskStarted::class,
            Event\TaskCreated::class,
            Event\TaskSuspended::class,
            Event\TaskStarted::class,
            Event\TaskBodyEnded::class,
            Event\TaskEnded::class,
            Event\TaskResumed::class,
            Event\TaskBodyEnded::class,
            Event\TaskEnded::class,
            Event\ObserverDetached::class,
        ]);
    }

    public function timedShieldSuspendsAndResumesItsCallerOnTheSameFiber(): void
    {
        $events = [];
        $dispatcher = new Dispatcher([
            static function (Event\TaskSuspended $event) use (&$events) {
                $events[] = ['suspended', $event->taskId, $event->target];
            },
            static function (Event\TaskResumed $event) use (&$events) {
                $events[] = ['resumed', $event->taskId];
            },
        ]);
        $cleanup = static function () use (&$events) {
            $events[] = ['cleanup'];
        };
        observe($dispatcher, static fn() => async(static fn() => shield($cleanup, timeout: sec(1))));

        Assert::same($events, [['suspended', 1, 2], ['cleanup'], ['resumed', 1]]);
    }

    public function taskLabelsPreserveZeroAndOmitTheEmptyKey(): void
    {
        $tasks = ['' => static fn() => 1, 0 => static fn() => 2];

        $runs = [static fn() => all($tasks), static fn() => allSettled($tasks), static fn() => some(2, $tasks)];

        foreach ($runs as $run) {
            $labels = [];
            $dispatcher = new Dispatcher([static function (Event\TaskCreated $event) use (&$labels) {
                if ($event->label !== null) {
                    $labels[] = $event->label;
                }
            }]);

            observe($dispatcher, $run);
            Assert::same($labels, ['0']);
        }
    }

    public function failedNestedAsyncReportsAnOrdinaryChildAndItsFailure(): void
    {
        $failure = new \DomainException();
        $outcomes = [];
        $dispatcher = new Dispatcher([
            static function (Event\TaskCreated $event) {
                Assert::false($event->isDaemon);
            },
            static function (Event\TaskEnded $event) use (&$outcomes) {
                $outcomes[] = [$event->outcome, $event->error];
            },
        ]);
        observe($dispatcher, static fn() => async(static function () use ($failure) {
            $body = static fn() => throw $failure;
            Assert::same(Tests\thrown(static fn() => async($body)), $failure);
            timeoutOr(\Thesis\Time\ZERO_DURATION, static fn() => null);
        }));
        Assert::same($outcomes, [
            [Event\Outcome::Failed, $failure],
            [Event\Outcome::Cancelled, null],
            [Event\Outcome::Returned, null],
        ]);
    }

    public function creationBeyondTheTraceDepthHasNoLocation(): void
    {
        $locations = [];
        $dispatcher = new Dispatcher([static function (Event\TaskCreated $event) use (&$locations) {
            $locations[] = $event->location;
        }]);
        // A native iterator calls async() with the item as its body and the key as its name.
        $iterator = new \CallbackFilterIterator(new \ArrayIterator(['root' => static fn() => true]), async(...));
        $call = $iterator->rewind(...);

        for ($i = 0; $i < 32; ++$i) {
            $call = new Once($call)->await(...);
        }
        observe($dispatcher, $call);
        Assert::same($locations, [null]);
    }

    public function observationsSubscribeOnlyToTheEventsWithListeners(): void
    {
        $onlyStarted = new Dispatcher([static function (Event\TaskStarted $event) {}]);
        observe($onlyStarted, static function () use ($onlyStarted) {
            $tracer = Internal\Tracer::$active;
            \assert($tracer !== null);
            Assert::null(new \ReflectionProperty($tracer, 'onTaskCreated')->getValue($tracer));
            Assert::same(new \ReflectionProperty($tracer, 'onTaskStarted')->getValue($tracer), $onlyStarted);
        });
    }

    public function nestedObservationsDetachIndependently(): void
    {
        $events = [];
        $record = static function (Event\TaskStarted|Event\ObserverDetached $event) use (&$events) {
            $events[] = $event::class;
        };
        $dispatcher = new Dispatcher([$record]);

        observe($dispatcher, static function () use ($dispatcher) {
            async(static fn() => null);
            observe($dispatcher, static fn() => async(static fn() => null));
            async(static fn() => null);
        });

        Assert::same($events, [
            Event\TaskStarted::class,
            Event\TaskStarted::class,
            Event\TaskStarted::class,
            Event\TaskStarted::class,
            Event\ObserverDetached::class,
        ]);
    }

    public function detachingTheInnerObservationPreservesDeliveryOrder(): void
    {
        $order = [];
        $first = new Dispatcher([static function (Event\TaskStarted $event) use (&$order) {
            $order[] = 'first';
        }]);
        $second = new Dispatcher([static function (Event\TaskStarted $event) use (&$order) {
            $order[] = 'second';
        }]);

        observe($first, static function () use ($first, $second) {
            observe($second, static function () use ($first) {
                observe($first, static fn() => async(static fn() => null));
                async(static fn() => null);
            });
        });

        Assert::same($order, ['first', 'second', 'first', 'first', 'second']);
    }

    public function interruptedWaitReportsResumptionBeforeTheCatch(): void
    {
        $events = [];
        $dispatcher = new Dispatcher([
            static function (Event\TaskResumed $event) use (&$events) {
                $events[] = 'resumed';
            },
        ]);
        observe($dispatcher, static function () use (&$events) {
            async(static function () use (&$events) {
                $fiber = \Fiber::getCurrent() ?? throw new \LogicException();
                Internal\LOOP->queue(static function () use ($fiber) {
                    $fiber->throw(new \DomainException());
                });
                unset($fiber);

                Assert::instanceOf(Tests\thrown(checkpoint(...)), \DomainException::class);
                $events[] = 'caught';
            });
        });

        Assert::same($events, ['resumed', 'caught']);
    }

    public function borrowedGroupReportsTheCallerOfCancelChildren(): void
    {
        $sources = [];
        $dispatcher = new Dispatcher([
            static function (Event\TaskCancellationRequested $event) use (&$sources) {
                $sources[] = [$event->taskId, $event->by];
            },
            static function (Event\TaskCreated $event) {},
        ]);
        observe($dispatcher, static fn() => async(static function (Group $owner) {
            $owner->task(static fn() => $owner->cancelChildren());
            $owner->task(static fn() => null);
        }));

        Assert::same($sources, [[2, 2], [3, 2]]);
    }

    public function deadlineCancelsBeforeTheBodyStarts(): void
    {
        $causes = [];
        $outcomes = [];
        $dispatcher = new Dispatcher([
            static function (Event\TaskCancellationRequested $event) use (&$causes) {
                $causes[] = $event->cause;
            },
            static function (Event\TaskEnded $event) use (&$outcomes) {
                $outcomes[] = $event->outcome;
            },
        ]);
        observe($dispatcher, static fn() => timeoutOr(\Thesis\Time\ZERO_DURATION, static fn() => 42, label: 'expired'));

        Assert::same($causes, [Event\CancelCause::Deadline]);
        Assert::same($outcomes, [Event\Outcome::Cancelled]);
    }
}
