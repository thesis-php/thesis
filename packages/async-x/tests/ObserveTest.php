<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Testo\Assert;
use Testo\Test;
use Thesis\Dispatcher;

#[Test]
final class ObserveTest
{
    public function tracesAJoinAndTheFinalOutcome(): void
    {
        $events = [];
        $record = static function (Event\TaskEvent|Event\ObserverDetached $event) use (&$events) {
            $events[] = $event::class;
            if ($event instanceof Event\TaskCreated) {
                Assert::same([$event->id, $event->parent], $event->name === 'root' ? [1, null] : [2, 1]);
            }
            if ($event instanceof Event\TaskSuspended) {
                Assert::same($event->target, 2);
            }
        };
        $dispatcher = new Dispatcher([$record]);

        $body = static fn(Group $group) => $group->task(static fn() => 42, name: 'child')->await();
        $value = observe($dispatcher, static fn(): int => async($body, name: 'root'));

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
                queue(static function () use ($fiber) {
                    $fiber->throw(new \DomainException());
                });
                unset($fiber);

                try {
                    delay(\Thesis\Time\sec(5));
                } catch (\DomainException) {
                    $events[] = 'caught';
                }
            });
        });

        Assert::same($events, ['resumed', 'caught']);
    }

    public function borrowedGroupReportsTheCallerOfCancelChildren(): void
    {
        $sources = [];
        $dispatcher = new Dispatcher([
            static function (Event\TaskCancellationRequested $event) use (&$sources) {
                $sources[] = [$event->id, $event->by];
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
        observe($dispatcher, static fn() => timeoutOr(\Thesis\Time\ZERO_DURATION, static fn() => 42, name: 'expired'));

        Assert::same($causes, [Event\CancelCause::Deadline]);
        Assert::same($outcomes, [Event\Outcome::Cancelled]);
    }
}
