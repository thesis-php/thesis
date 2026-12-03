<?php

declare(strict_types=1);

namespace Thesis\AsyncTrace;

use Thesis\AsyncTrace\Internal\Describe;
use Thesis\AsyncTrace\Internal\Seconds;
use Thesis\AsyncX\Event\TaskBodyEnded;
use Thesis\AsyncX\Event\TaskCancellationRequested;
use Thesis\AsyncX\Event\TaskCreated;
use Thesis\AsyncX\Event\TaskEnded;
use Thesis\AsyncX\Event\TaskEvent;
use Thesis\AsyncX\Event\TaskResumed;
use Thesis\AsyncX\Event\TaskStarted;
use Thesis\AsyncX\Event\TaskSuspended;
use Thesis\Dispatcher\Subscriber;
use Time\Duration;

/**
 * Keeps every event of `Thesis\AsyncX\Event` as a line of text, `<seconds> #<scope> <what>`:
 * `1 #2 suspended in Thesis\AsyncX\delay`. On virtual time the lines are the same on every run,
 * so a test compares them with what it expects. Give it to the dispatcher: `new Dispatcher([$log])`.
 *
 * The lines stay in memory, it is for a test or a short program, not for a process that lives long.
 *
 * @api
 */
final class TextLog implements Subscriber
{
    /**
     * @var list<non-empty-string>
     */
    public private(set) array $lines = [];

    /**
     * The first event: the time of every line is the seconds since it.
     */
    private ?Duration $origin = null;

    #[\Override]
    public function listeners(): iterable
    {
        yield $this->onTaskCreated(...);
        yield $this->onTaskStarted(...);
        yield $this->onTaskSuspended(...);
        yield $this->onTaskResumed(...);
        yield $this->onTaskCancellationRequested(...);
        yield $this->onTaskBodyEnded(...);
        yield $this->onTaskEnded(...);
    }

    private function onTaskCreated(TaskCreated $event): void
    {
        $this->add($event, Describe::label($event) . ' in ' . self::scope($event->parent));
    }

    private function onTaskStarted(TaskStarted $event): void
    {
        $this->add($event, 'started');
    }

    private function onTaskSuspended(TaskSuspended $event): void
    {
        $what = $event->caller === null ? 'suspended' : 'suspended in ' . $event->caller->callee;
        $this->add($event, $what . ($event->target === null ? '' : ' waiting for #' . $event->target));
    }

    private function onTaskResumed(TaskResumed $event): void
    {
        $this->add($event, 'resumed');
    }

    private function onTaskCancellationRequested(TaskCancellationRequested $event): void
    {
        $source = $event->by === null ? '' : ' by #' . $event->by;
        $this->add($event, 'cancel requested: ' . $event->cause->name . $source);
    }

    private function onTaskBodyEnded(TaskBodyEnded $event): void
    {
        $this->add($event, 'body ended' . self::error($event->error));
    }

    private function onTaskEnded(TaskEnded $event): void
    {
        $this->add($event, strtolower($event->outcome->name) . self::error($event->error));
    }

    private static function scope(?int $scope): string
    {
        return $scope === null ? 'root' : '#' . $scope;
    }

    private static function error(?\Throwable $error): string
    {
        return $error === null ? '' : ' with ' . new \ReflectionClass($error)->getShortName();
    }

    /**
     * @param non-empty-string $what
     */
    private function add(TaskEvent $event, string $what): void
    {
        $this->origin ??= $event->at;
        $seconds = Seconds::format($event->at->sub($this->origin));
        $this->lines[] = \sprintf('%s #%d %s', $seconds, $event->id, $what);
    }
}
