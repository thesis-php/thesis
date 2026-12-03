<?php

declare(strict_types=1);

namespace Thesis\AsyncTrace;

use Thesis\AsyncTrace\Internal\Describe;
use Thesis\AsyncX\Event\CancelCause;
use Thesis\AsyncX\Event\ObserverDetached;
use Thesis\AsyncX\Event\Outcome;
use Thesis\AsyncX\Event\TaskCancellationRequested;
use Thesis\AsyncX\Event\TaskCreated;
use Thesis\AsyncX\Event\TaskEnded;
use Thesis\Dispatcher;
use Thesis\Dispatcher\Subscriber;

/**
 * Reports the original request when a task ends cancelled. Descendants inherit the initiating cause.
 *
 * @api
 */
final readonly class CancellationTracker implements Subscriber
{
    /**
     * @var \WeakMap<Dispatcher, array<int, non-empty-string>>
     */
    private \WeakMap $tasks;

    /**
     * @var \WeakMap<Dispatcher, array<int, CancelOrigin>>
     */
    private \WeakMap $origins;

    public function __construct()
    {
        $this->tasks = new \WeakMap();
        $this->origins = new \WeakMap();
    }

    #[\Override]
    public function listeners(): iterable
    {
        yield $this->onTaskCreated(...);
        yield $this->onTaskCancellationRequested(...);
        yield $this->onTaskEnded(...);
        yield $this->onObserverDetached(...);
    }

    private function onTaskCreated(TaskCreated $event, Dispatcher $dispatcher): void
    {
        $this->tasks[$dispatcher] ??= [];
        $this->tasks[$dispatcher][$event->id] = Describe::scope($event);
    }

    private function onTaskCancellationRequested(TaskCancellationRequested $event, Dispatcher $dispatcher): void
    {
        $what = $this->tasks[$dispatcher][$event->id] ?? '#' . $event->id;
        $by = $event->by === null ? 'the main program' : ($this->tasks[$dispatcher][$event->by] ?? '#' . $event->by);
        $parent = $event->cause === CancelCause::Parent && $event->by !== null
            ? $this->origins[$dispatcher][$event->by] ?? null
            : null;
        $reason = $parent->reason ?? match ($event->cause) {
            CancelCause::Parent => 'the cancellation of ' . $by,
            CancelCause::ChildFailure => 'the failure of ' . $by,
            CancelCause::Deadline => 'the deadline of ' . $what,
            CancelCause::Handle => 'Task::cancel() in ' . $by,
            CancelCause::CancelChildren => 'Group::cancelChildren() in ' . $by,
            CancelCause::DaemonsAfterTasks => 'the end of the tasks of ' . $by,
        };

        $this->origins[$dispatcher] ??= [];
        $this->origins[$dispatcher][$event->id] = new CancelOrigin(
            scope: $event->id,
            what: $what,
            at: $parent->at ?? $event->at,
            cause: $parent->cause ?? $event->cause,
            by: $parent === null ? $event->by : $parent->by,
            reason: $reason,
        );
    }

    private function onTaskEnded(TaskEnded $event, Dispatcher $dispatcher): void
    {
        $origin = $this->origins[$dispatcher][$event->id] ?? null;
        if (isset($this->tasks[$dispatcher])) {
            unset($this->tasks[$dispatcher][$event->id]);
        }
        if (isset($this->origins[$dispatcher])) {
            unset($this->origins[$dispatcher][$event->id]);
        }
        if ($event->outcome === Outcome::Cancelled && $origin !== null) {
            $dispatcher->dispatch($origin);
        }
    }

    private function onObserverDetached(ObserverDetached $event, Dispatcher $dispatcher): void
    {
        unset($this->tasks[$dispatcher], $this->origins[$dispatcher]);
    }
}
