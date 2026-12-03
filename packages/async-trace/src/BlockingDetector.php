<?php

declare(strict_types=1);

namespace Thesis\AsyncTrace;

use Thesis\AsyncTrace\Internal\Describe;
use Thesis\AsyncTrace\Internal\Run;
use Thesis\AsyncX\Event\ObserverDetached;
use Thesis\AsyncX\Event\TaskBodyEnded;
use Thesis\AsyncX\Event\TaskCreated;
use Thesis\AsyncX\Event\TaskEvent;
use Thesis\AsyncX\Event\TaskResumed;
use Thesis\AsyncX\Event\TaskStarted;
use Thesis\AsyncX\Event\TaskSuspended;
use Thesis\Dispatcher;
use Thesis\Dispatcher\Subscriber;
use Time\Duration;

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

    #[\Override]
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
        $this->tasks[$dispatcher][$event->id] = Describe::scope($event);
    }

    private function onTaskStarted(TaskStarted $event, Dispatcher $dispatcher): void
    {
        $this->begin($event, $dispatcher, 'the start of the task');
    }

    private function onTaskSuspended(TaskSuspended $event, Dispatcher $dispatcher): void
    {
        $wait = $event->caller === null ? 'a wait of unknown code' : (string) $event->caller;
        $this->end($event, $dispatcher, $wait);
        $this->waits[$dispatcher] ??= [];
        $this->waits[$dispatcher][$event->id] = $wait;
    }

    private function onTaskResumed(TaskResumed $event, Dispatcher $dispatcher): void
    {
        $this->begin($event, $dispatcher, $this->waits[$dispatcher][$event->id] ?? 'a wait of unknown code');
    }

    private function onTaskBodyEnded(TaskBodyEnded $event, Dispatcher $dispatcher): void
    {
        $this->end($event, $dispatcher, 'the end of the task body');
        if (isset($this->tasks[$dispatcher])) {
            unset($this->tasks[$dispatcher][$event->id]);
        }
        if (isset($this->waits[$dispatcher])) {
            unset($this->waits[$dispatcher][$event->id]);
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
            scope: $event->id,
            what: $this->tasks[$dispatcher][$event->id] ?? '#' . $event->id,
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
        if ($run === null || $run->scope !== $event->id) {
            return;
        }

        $duration = $event->at->sub($run->at);
        if ($duration > $this->threshold) {
            $dispatcher->dispatch(new BlockingRun($run->scope, $run->what, $run->at, $duration, $run->from, $to));
        }
    }
}
