<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Thesis\Async\Event\CancelCause;
use Thesis\Suppressed;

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
     * @var array<int|'call', \Throwable> in completion order
     */
    private array $failures = [];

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

        if ($child->kind === TaskKind::Daemon) {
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
            if ($child->kind === TaskKind::Call || $child->kind === TaskKind::ShieldedCall) {
                // The owner can have only one pending call. Other children may fail before it resumes.
                $this->failures['call'] = $child->error;
            } else {
                $this->failures[] = $child->error;
            }
        }
    }

    public function deliverCallFailure(): void
    {
        unset($this->failures['call']);
    }

    public function collectFailures(?\Throwable $primary): ?\Throwable
    {
        foreach ($this->failures as $error) {
            $primary = Suppressed::combine($primary, $error);
        }

        return $primary;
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
