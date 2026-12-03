<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Thesis\AsyncX\Event\CancelCause;

/**
 * @internal
 */
final class Children
{
    /**
     * @var array<int, Task>
     */
    private array $tasks = [];

    /**
     * @var array<int, Task>
     */
    private array $daemons = [];

    /**
     * @var array<int, Task> in completion order
     */
    private array $unhandledChildFailures = [];

    private bool $isCancellationRequested = false;

    private bool $daemonCancellationRequested = false;

    public bool $hasTasks {
        get => $this->tasks !== [];
    }

    public bool $hasDaemons {
        get => $this->daemons !== [];
    }

    public function addTask(Task $child): void
    {
        $this->isCancellationRequested = false;
        $this->tasks[spl_object_id($child)] = $child;
    }

    public function addDaemon(Task $child): void
    {
        $this->isCancellationRequested = false;
        $this->daemonCancellationRequested = false;
        $this->daemons[spl_object_id($child)] = $child;
    }

    public function remove(Task $child): void
    {
        $id = spl_object_id($child);
        unset($this->tasks[$id], $this->daemons[$id]);

        if ($child->error !== null) {
            $this->unhandledChildFailures[$id] = $child;
        }
    }

    public function acknowledgeFailure(Task $child): void
    {
        unset($this->unhandledChildFailures[spl_object_id($child)]);
    }

    public function collectFailures(?\Throwable $primary): ?\Throwable
    {
        foreach ($this->unhandledChildFailures as $child) {
            $error = $child->error;
            \assert($error !== null);

            if ($primary === null) {
                $primary = $error;
            } else {
                addSuppressed($primary, $error);
            }
        }

        $this->unhandledChildFailures = [];

        return $primary;
    }

    public function cancel(CancelCause $cause, ?Task $by): void
    {
        if ($this->isCancellationRequested) {
            return;
        }

        $this->isCancellationRequested = true;

        foreach ($this->tasks as $task) {
            $task->requestCancellation($cause, $by);
        }

        $this->cancelDaemons($cause, $by);
    }

    public function cancelDaemons(CancelCause $cause, ?Task $by): void
    {
        if ($this->daemonCancellationRequested) {
            return;
        }

        foreach ($this->daemons as $daemon) {
            $daemon->requestCancellation($cause, $by);
        }

        $this->daemonCancellationRequested = true;
    }
}
