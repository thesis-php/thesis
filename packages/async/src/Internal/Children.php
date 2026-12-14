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
     * @var array<int, \Throwable> in completion order
     */
    private array $failures = [];

    // The parent can await only one child at a time. More children can finish before it resumes.
    private ?int $awaitedFailure = null;

    private bool $isCancellationRequested = false;

    public bool $hasTasks {
        get => $this->tasks !== [];
    }

    public bool $hasDaemons {
        get => $this->daemons !== [];
    }

    public function add(Task $child): void
    {
        $this->isCancellationRequested = false;

        if ($child->daemon) {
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
            $this->failures[] = $child->error;

            if ($child->isAwaitedByParent) {
                $this->awaitedFailure = array_key_last($this->failures);
            }
        }
    }

    public function acknowledgeFailure(): void
    {
        \assert($this->awaitedFailure !== null);
        unset($this->failures[$this->awaitedFailure]);
    }

    public function collectFailures(?\Throwable $primary): ?\Throwable
    {
        foreach ($this->failures as $error) {
            $primary = combineFailures($primary, $error);
        }

        return $primary;
    }

    public function requestCancellation(CancelCause $cause, ?Task $by, bool $explicit = false): void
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
            $task->requestCancellation($cause, $by, $explicit);
        }

        foreach ($this->daemons as $daemon) {
            $daemon->requestCancellation($cause, $by, $explicit);
        }
    }
}
