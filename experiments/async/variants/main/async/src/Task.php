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
     * Requests cancellation of this task and its descendants.
     */
    public function cancel(): void;

    /**
     * @throws \Throwable if the task body or an unhandled child failed
     * @throws TaskCancelled if the awaited task was cancelled
     */
    public function await(): mixed;
}
