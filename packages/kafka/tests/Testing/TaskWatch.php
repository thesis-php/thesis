<?php

declare(strict_types=1);

namespace Thesis\Kafka\Testing;

use Thesis\Async\Event\TaskCreated;
use Thesis\Async\Event\TaskEnded;
use Thesis\Dispatcher;

/**
 * The tasks of a step of {@see Kafka::tasksLeftAfter()} that have not ended yet. While the step runs,
 * it watches every new task. After {@see stopWatchingNewTasks()}, only the children of the watched ones.
 *
 * @internal
 */
final class TaskWatch
{
    /**
     * The tasks that have not ended, by id.
     *
     * @var array<int, non-empty-string>
     */
    public private(set) array $alive = [];

    public readonly Dispatcher $dispatcher;

    /**
     * @var array<int, true>
     */
    private array $watched = [];

    private bool $watchesNewTasks = true;

    public function __construct()
    {
        $this->dispatcher = new Dispatcher([$this->created(...), $this->ended(...)]);
    }

    public function stopWatchingNewTasks(): void
    {
        $this->watchesNewTasks = false;
    }

    private function created(TaskCreated $event): void
    {
        if (!$this->watchesNewTasks && !isset($this->watched[$event->parent ?? -1])) {
            return;
        }

        $this->watched[$event->taskId] = true;
        $this->alive[$event->taskId] = \sprintf(
            '%s#%d at %s',
            $event->label ?? ($event->isDaemon ? 'daemon' : 'task'),
            $event->taskId,
            $event->location ?? 'an unknown location',
        );
    }

    private function ended(TaskEnded $event): void
    {
        unset($this->alive[$event->taskId]);
    }
}
