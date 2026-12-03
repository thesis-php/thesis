<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

/**
 * @api
 *
 * @template-covariant T = mixed
 */
interface Task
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
     * @return T
     * @throws \Throwable if the task body or an unhandled child failed
     * @throws Cancelled if the calling task was cancelled
     * @throws TaskCancelled if the awaited task was cancelled
     */
    public function await(): mixed;
}
