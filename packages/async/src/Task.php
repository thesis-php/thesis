<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * The runtime returns a handle for each child task. Application code must not implement or extend this interface.
 *
 * @api
 *
 * @phpstan-sealed Internal\Task
 *
 * @template-covariant T = mixed
 * @extends Awaitable<T>
 */
interface Task extends Awaitable
{
    /**
     * True once the body and all descendants have finished, including after failure or cancellation.
     */
    public bool $isDone { get; }

    /**
     * Requests cancellation of this task and its descendants, except inside a timed shield.
     * The owner and siblings can continue.
     */
    public function cancel(): void;

    /**
     * Waits for completion. Awaiting a task leaves its failure in the group that started it.
     * If that failure cancels the caller, the wait observes the caller's cancellation first.
     *
     * @throws \Throwable if the task body or a child failed
     * @throws TaskCancelled if the awaited task was cancelled
     * @throws Cancelled if the caller is cancelled outside a shield, even when the result is ready
     */
    public function await(): mixed;
}
