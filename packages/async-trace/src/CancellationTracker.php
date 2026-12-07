<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Thesis\Async\Event\CancelCause;
use Thesis\Async\Event\ObserverDetached;
use Thesis\Async\Event\Outcome;
use Thesis\Async\Event\TaskCancellationRequested;
use Thesis\Async\Event\TaskCreated;
use Thesis\Async\Event\TaskEnded;
use Thesis\Async\Trace\Internal\Describe;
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
        $this->tasks[$dispatcher][$event->taskId] = Describe::scope($event);
    }

    private function onTaskCancellationRequested(TaskCancellationRequested $event, Dispatcher $dispatcher): void
    {
        $what = $this->tasks[$dispatcher][$event->taskId] ?? '#' . $event->taskId;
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
        $this->origins[$dispatcher][$event->taskId] = new CancelOrigin(
            scope: $event->taskId,
            what: $what,
            at: $parent->at ?? $event->at,
            cause: $parent->cause ?? $event->cause,
            by: $parent === null ? $event->by : $parent->by,
            reason: $reason,
        );
    }

    private function onTaskEnded(TaskEnded $event, Dispatcher $dispatcher): void
    {
        $origin = $this->origins[$dispatcher][$event->taskId] ?? null;

        if (isset($this->tasks[$dispatcher])) {
            unset($this->tasks[$dispatcher][$event->taskId]);
        }

        if (isset($this->origins[$dispatcher])) {
            unset($this->origins[$dispatcher][$event->taskId]);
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
