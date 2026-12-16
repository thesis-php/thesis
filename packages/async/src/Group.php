<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * The runtime passes a group to each task body. Application code must not implement or extend this interface.
 *
 * @api
 *
 * @phpstan-sealed Internal\Task
 */
interface Group
{
    /**
     * Starts a child whose failure cancels this group, even while the owner awaits the child.
     *
     * @template T
     * @param callable(self): T $body
     * @param ?non-empty-string $label
     * @return Task<T>
     * @throws Cancelled if the group and the calling task were cancelled
     * @throws TaskCancelled if the group is still finishing after cancellation and the caller is active
     * @throws \LogicException if the group has finished or is shutting down
     */
    public function task(callable $body, ?string $label = null): Task;

    /**
     * Starts a child cancelled when the group body and its ordinary children finish.
     * A daemon failure cancels the group just like an ordinary child failure.
     *
     * @template T
     * @param callable(self): T $body
     * @param ?non-empty-string $label
     * @return Task<T>
     * @throws Cancelled if the group and the calling task were cancelled
     * @throws TaskCancelled if the group is still finishing after cancellation and the caller is active
     * @throws \LogicException if the group has finished or is shutting down
     */
    public function daemon(callable $body, ?string $label = null): Task;

    /**
     * Requests cancellation of current child tasks and daemons. A timed shield keeps running.
     * The owner can continue and start new children. Failures during cleanup still fail the group.
     */
    public function cancelChildren(): void;
}
