<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Thesis\Async\Event\CancelCause;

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

    public bool $hasTasks {
        get => $this->tasks !== [];
    }

    public bool $hasDaemons {
        get => $this->daemons !== [];
    }

    public function add(Task $child, bool $daemon): void
    {
        $this->isCancellationRequested = false;

        if ($daemon) {
            $this->daemons[spl_object_id($child)] = $child;
        } else {
            $this->tasks[spl_object_id($child)] = $child;
        }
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

            $primary = combineFailures($primary, $error);
        }

        $this->unhandledChildFailures = [];

        return $primary;
    }

    public function cancelExplicitly(?Task $by): void
    {
        if ($this->isCancellationRequested) {
            // Every child already ignores repeated cancellation. Skip a second walk.
            // @infection-ignore ReturnRemoval
            return;
        }

        // The flag only saves another walk through children already cancelled.
        // @infection-ignore TrueValue
        $this->isCancellationRequested = true;

        foreach ($this->tasks as $task) {
            $task->cancelExplicitly(CancelCause::CancelChildren, $by);
        }

        foreach ($this->daemons as $daemon) {
            $daemon->cancelExplicitly(CancelCause::CancelChildren, $by);
        }
    }

    public function requestCancellation(CancelCause $cause, ?Task $by): void
    {
        if ($this->isCancellationRequested) {
            // Every child already ignores repeated cancellation. Skip a second walk.
            // @infection-ignore ReturnRemoval
            return;
        }

        // The flag only saves another walk through children already cancelled.
        // @infection-ignore TrueValue
        $this->isCancellationRequested = true;

        foreach ($this->tasks as $task) {
            $task->requestCancellation($cause, $by);
        }

        foreach ($this->daemons as $daemon) {
            $daemon->requestCancellation($cause, $by);
        }
    }
}
