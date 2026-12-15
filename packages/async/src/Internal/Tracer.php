<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Thesis\Async\Event\CancelCause;
use Thesis\Async\Event\ObserverDetached;
use Thesis\Async\Event\Outcome;
use Thesis\Async\Event\TaskBodyEnded;
use Thesis\Async\Event\TaskCancellationRequested;
use Thesis\Async\Event\TaskCreated;
use Thesis\Async\Event\TaskEnded;
use Thesis\Async\Event\TaskEvent;
use Thesis\Async\Event\TaskResumed;
use Thesis\Async\Event\TaskStarted;
use Thesis\Async\Event\TaskSuspended;
use Thesis\Dispatcher;
use Thesis\SourceLocation\CallSite;
use Time\Duration;

/**
 * @internal
 */
final class Tracer
{
    private const int CALLER_DEPTH = 32;

    public static ?self $active = null;

    /**
     * @return \Closure(): void
     */
    public static function attach(Dispatcher $dispatcher): \Closure
    {
        $tracer = self::$active ??= new self();
        $tracer->dispatchers[] = $dispatcher;
        $key = array_key_last($tracer->dispatchers);
        $tracer->refreshDispatchers();

        return static fn() => $tracer->detach($key, $dispatcher);
    }

    /**
     * @var array<int, Dispatcher>
     */
    private array $dispatchers = [];

    private ?Dispatcher $onTaskCreated = null;

    private ?Dispatcher $onTaskStarted = null;

    private ?Dispatcher $onTaskSuspended = null;

    private ?Dispatcher $onTaskResumed = null;

    private ?Dispatcher $onTaskCancellationRequested = null;

    private ?Dispatcher $onTaskBodyEnded = null;

    private ?Dispatcher $onTaskEnded = null;

    /**
     * @var \WeakMap<Task, positive-int>
     */
    private readonly \WeakMap $ids;

    /**
     * @var non-negative-int
     */
    private int $lastId = 0;

    private function __construct()
    {
        $this->ids = new \WeakMap();
    }

    /**
     * Observations may end in any order: their calls run in different fibers.
     */
    private function detach(int $key, Dispatcher $dispatcher): void
    {
        if (!isset($this->dispatchers[$key])) {
            return;
        }

        unset($this->dispatchers[$key]);
        $this->refreshDispatchers();

        if ($this->dispatchers === [] && self::$active === $this) {
            self::$active = null;
        }

        if (!\in_array($dispatcher, $this->dispatchers, true)) {
            $dispatcher->for(ObserverDetached::class)?->dispatch(new ObserverDetached());
        }
    }

    /**
     * @param ?non-empty-string $label
     */
    public function taskCreated(Task $task, ?Task $parent, bool $isDaemon, ?string $label, ?Duration $limit): void
    {
        if ($this->onTaskCreated === null) {
            return;
        }

        $parentId = $parent === null ? null : $this->id($parent);
        $id = $this->id($task);

        $this->onTaskCreated->dispatch(new TaskCreated(
            taskId: $id,
            at: LOOP->now(),
            parent: $parentId,
            isDaemon: $isDaemon,
            label: $label,
            limit: $limit,
            location: CallSite::outside([\dirname(__DIR__)], self::CALLER_DEPTH)?->location,
        ));
    }

    public function taskStarted(Task $task): void
    {
        $this->onTaskStarted?->dispatch(new TaskStarted(
            taskId: $this->id($task),
            at: LOOP->now(),
        ));
    }

    public function taskSuspended(?Task $target): void
    {
        if ($this->onTaskSuspended === null || ($task = Task::current()) === null) {
            return;
        }

        $this->onTaskSuspended->dispatch(new TaskSuspended(
            taskId: $this->id($task),
            at: LOOP->now(),
            callSite: CallSite::outside([\dirname(__DIR__)], self::CALLER_DEPTH),
            target: $target === null ? null : $this->id($target),
        ));
    }

    public function taskResumed(): void
    {
        if ($this->onTaskResumed === null || ($task = Task::current()) === null) {
            return;
        }

        $this->onTaskResumed->dispatch(new TaskResumed(
            taskId: $this->id($task),
            at: LOOP->now(),
        ));
    }

    public function taskCancellationRequested(Task $task, CancelCause $cause, ?Task $by): void
    {
        $this->onTaskCancellationRequested?->dispatch(new TaskCancellationRequested(
            taskId: $this->id($task),
            at: LOOP->now(),
            cause: $cause,
            by: $by === null ? null : $this->id($by),
        ));
    }

    public function taskBodyEnded(Task $task, ?\Throwable $error): void
    {
        $this->onTaskBodyEnded?->dispatch(new TaskBodyEnded(
            taskId: $this->id($task),
            at: LOOP->now(),
            error: $error,
        ));
    }

    public function taskEnded(Task $task, bool $cancelled, ?\Throwable $error): void
    {
        $this->onTaskEnded?->dispatch(new TaskEnded(
            taskId: $this->id($task),
            at: LOOP->now(),
            outcome: match (true) {
                $error !== null => Outcome::Failed,
                $cancelled => Outcome::Cancelled,
                default => Outcome::Returned,
            },
            error: $error,
        ));
    }

    /**
     * @return positive-int
     */
    private function id(Task $task): int
    {
        return $this->ids[$task] ??= ++$this->lastId;
    }

    private function refreshDispatchers(): void
    {
        $this->onTaskCreated = $this->collect(TaskCreated::class);
        $this->onTaskStarted = $this->collect(TaskStarted::class);
        $this->onTaskSuspended = $this->collect(TaskSuspended::class);
        $this->onTaskResumed = $this->collect(TaskResumed::class);
        $this->onTaskCancellationRequested = $this->collect(TaskCancellationRequested::class);
        $this->onTaskBodyEnded = $this->collect(TaskBodyEnded::class);
        $this->onTaskEnded = $this->collect(TaskEnded::class);
    }

    /**
     * @param class-string<TaskEvent> $class
     */
    private function collect(string $class): ?Dispatcher
    {
        $targets = [];

        foreach ($this->dispatchers as $dispatcher) {
            if ($dispatcher->for($class) !== null) {
                $targets[] = $dispatcher;
            }
        }

        return match (\count($targets)) {
            0 => null,
            1 => $targets[0],
            default => new Dispatcher(array_map(
                static fn(Dispatcher $target) => $target->dispatch(...),
                $targets,
            )),
        };
    }
}
