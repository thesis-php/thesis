<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Thesis\Async\Event\ObserverDetached;
use Thesis\Async\Event\TaskBodyEnded;
use Thesis\Async\Event\TaskCreated;
use Thesis\Async\Event\TaskEvent;
use Thesis\Async\Event\TaskResumed;
use Thesis\Async\Event\TaskStarted;
use Thesis\Async\Event\TaskSuspended;
use Thesis\Async\Trace\Internal\Describe;
use Thesis\Async\Trace\Internal\Run;
use Thesis\Dispatcher;
use Thesis\Dispatcher\Subscriber;
use Time\Duration;
use function Thesis\Formatter\formatCallSite;

/**
 * Reports a continuous run of task code longer than the threshold when it yields or its body ends.
 *
 * @api
 */
final readonly class BlockingDetector implements Subscriber
{
    /**
     * @var \WeakMap<Dispatcher, array<int, non-empty-string>>
     */
    private \WeakMap $tasks;

    /**
     * @var \WeakMap<Dispatcher, array<int, non-empty-string>>
     */
    private \WeakMap $waits;

    /**
     * @var \WeakMap<Dispatcher, Run>
     */
    private \WeakMap $runs;

    public function __construct(
        private Duration $threshold,
    ) {
        $this->tasks = new \WeakMap();
        $this->waits = new \WeakMap();
        $this->runs = new \WeakMap();
    }

    public function listeners(): iterable
    {
        yield $this->onTaskCreated(...);
        yield $this->onTaskStarted(...);
        yield $this->onTaskSuspended(...);
        yield $this->onTaskResumed(...);
        yield $this->onTaskBodyEnded(...);
        yield $this->onObserverDetached(...);
    }

    private function onTaskCreated(TaskCreated $event, Dispatcher $dispatcher): void
    {
        $this->tasks[$dispatcher] ??= [];
        $this->tasks[$dispatcher][$event->taskId] = Describe::scope($event);
    }

    private function onTaskStarted(TaskStarted $event, Dispatcher $dispatcher): void
    {
        $this->begin($event, $dispatcher, 'the start of the task');
    }

    private function onTaskSuspended(TaskSuspended $event, Dispatcher $dispatcher): void
    {
        $wait = $event->callSite === null ? 'a wait of unknown code' : formatCallSite($event->callSite);
        $this->end($event, $dispatcher, $wait);
        $this->waits[$dispatcher] ??= [];
        $this->waits[$dispatcher][$event->taskId] = $wait;
    }

    private function onTaskResumed(TaskResumed $event, Dispatcher $dispatcher): void
    {
        $this->begin($event, $dispatcher, $this->waits[$dispatcher][$event->taskId] ?? 'a wait of unknown code');
    }

    private function onTaskBodyEnded(TaskBodyEnded $event, Dispatcher $dispatcher): void
    {
        $this->end($event, $dispatcher, 'the end of the task body');

        if (isset($this->tasks[$dispatcher])) {
            unset($this->tasks[$dispatcher][$event->taskId]);
        }

        if (isset($this->waits[$dispatcher])) {
            unset($this->waits[$dispatcher][$event->taskId]);
        }
    }

    private function onObserverDetached(ObserverDetached $event, Dispatcher $dispatcher): void
    {
        unset($this->tasks[$dispatcher], $this->waits[$dispatcher], $this->runs[$dispatcher]);
    }

    /**
     * @param non-empty-string $from
     */
    private function begin(TaskEvent $event, Dispatcher $dispatcher, string $from): void
    {
        $this->runs[$dispatcher] = new Run(
            scope: $event->taskId,
            what: $this->tasks[$dispatcher][$event->taskId] ?? '#' . $event->taskId,
            at: $event->at,
            from: $from,
        );
    }

    /**
     * @param non-empty-string $to
     */
    private function end(TaskEvent $event, Dispatcher $dispatcher, string $to): void
    {
        $run = $this->runs[$dispatcher] ?? null;
        unset($this->runs[$dispatcher]);

        if ($run === null || $run->scope !== $event->taskId) {
            return;
        }

        $duration = $event->at->sub($run->at);

        if ($duration > $this->threshold) {
            $dispatcher->dispatch(new BlockingRun($run->scope, $run->what, $run->at, $duration, $run->from, $to));
        }
    }
}
