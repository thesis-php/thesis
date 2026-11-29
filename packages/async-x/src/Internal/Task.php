<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Thesis\AsyncX\Cancelled;
use Thesis\AsyncX\Group;
use Thesis\AsyncX\Task as TaskI;
use Thesis\AsyncX\TaskCancelled;

/**
 * One node per task. Its body can spawn children through Group, and its caller can await it through Task.
 *
 * @internal
 *
 * @template-covariant T = mixed
 * @implements TaskI<T>
 */
final class Task implements TaskI, Group
{
    /**
     * @template R
     * @param callable(Group): R $body
     * @return self<R>
     */
    public static function start(callable $body): self
    {
        $parent = self::current();

        return $parent?->task($body) ?? new self($body, null);
    }

    public static function current(): ?self
    {
        $fiber = \Fiber::getCurrent();

        return $fiber === null ? null : (CURRENT_TASK[$fiber] ?? null);
    }

    /**
     * @var T|null
     */
    private mixed $result = null;

    private ?\Throwable $error = null;

    private ?Cancelled $cancellation = null;

    private ?Suspension $suspension = null;

    private bool $isShielded = false;

    private bool $stoppingDaemons = false;

    private bool $isBodyFinished = false;

    /**
     * @var array<int, Suspension>
     */
    private array $waiters = [];

    /**
     * @var array<int, self>
     */
    private array $pendingTasks = [];

    /**
     * @var array<int, self>
     */
    private array $pendingDaemons = [];

    /**
     * @var array<int, self> in completion order, until the parent awaits the child or finishes
     */
    private array $failedChildren = [];

    /**
     * @param callable(Group): T $body
     */
    private function __construct(
        callable $body,
        private readonly ?self $parent,
    ) {
        LOOP->startTask(function () use ($body): void {
            CURRENT_TASK->offsetSet(\Fiber::getCurrent() ?? throw new \LogicException(), $this);

            try {
                $this->throwIfCancelled();
                $this->result = $body($this);
            } catch (\Throwable $error) {
                if ($error !== $this->cancellation) {
                    $this->error = $error;
                }
            } finally {
                CURRENT_TASK->offsetUnset(\Fiber::getCurrent() ?? throw new \LogicException());
            }

            $this->isBodyFinished = true;
            $this->finishIfComplete();
        });
    }

    public function cancel(): void
    {
        if ($this->cancellation !== null || $this->isComplete()) {
            return;
        }

        $this->cancellation = $this->parent->cancellation ?? new Cancelled();
        $this->suspension?->resume();

        foreach ($this->pendingTasks as $task) {
            $task->cancel();
        }

        foreach ($this->pendingDaemons as $daemon) {
            $daemon->cancel();
        }
    }

    /**
     * @template R
     * @param callable(): R $body
     * @return R
     */
    public function shield(callable $body): mixed
    {
        $previous = $this->isShielded;

        $this->isShielded = true;

        try {
            return $body();
        } finally {
            $this->isShielded = $previous;
        }
    }

    public function suspend(Suspension $suspension): void
    {
        \assert($this === self::current(), 'Only the current task can suspend itself.');

        if ($this->isShielded) {
            $suspension->suspend();

            return;
        }

        $this->throwIfCancelled();
        $this->suspension = $suspension;

        try {
            $suspension->suspend();
            $this->throwIfCancelled();
        } finally {
            $this->suspension = null;
        }
    }

    public function await(): mixed
    {
        $caller = self::current();

        $this->waitForCompletion($caller);

        if ($this->error !== null) {
            if ($this->parent !== null && $caller === $this->parent) {
                unset($this->parent->failedChildren[spl_object_id($this)]);
            }

            throw $this->error;
        }

        if ($this->cancellation !== null) {
            throw new TaskCancelled(previous: $this->cancellation);
        }

        /** @var T */
        return $this->result;
    }

    public function task(callable $body): self
    {
        $task = $this->startChild($body);
        $this->pendingTasks[spl_object_id($task)] = $task;

        return $task;
    }

    public function daemon(callable $body): self
    {
        $daemon = $this->startChild($body);
        $this->pendingDaemons[spl_object_id($daemon)] = $daemon;

        return $daemon;
    }

    /**
     * @template R
     * @param callable(Group): R $body
     * @return self<R>
     */
    private function startChild(callable $body): self
    {
        if ($this->isComplete()) {
            throw new \LogicException('The group has finished.');
        }

        if ($this->cancellation !== null) {
            self::current()?->throwIfCancelled();

            throw new TaskCancelled(previous: $this->cancellation);
        }

        if ($this->stoppingDaemons) {
            throw new \LogicException('The group is stopping its daemons.');
        }

        return new self($body, $this);
    }

    private function waitForCompletion(?self $caller): void
    {
        if ($this->isComplete()) {
            if ($caller !== null && !$caller->isShielded) {
                $caller->throwIfCancelled();
            }

            return;
        }

        $suspension = new Suspension();
        $id = spl_object_id($suspension);

        $this->waiters[$id] = $suspension;

        try {
            if ($caller !== null) {
                $caller->suspend($suspension);
            } else {
                $suspension->suspend();
            }
        } finally {
            unset($this->waiters[$id]);
        }
    }

    private function throwIfCancelled(): void
    {
        if ($this->cancellation !== null) {
            throw $this->cancellation;
        }
    }

    private function isComplete(): bool
    {
        return $this->isBodyFinished && $this->pendingTasks === [] && $this->pendingDaemons === [];
    }

    private function finishIfComplete(): void
    {
        if (!$this->isBodyFinished || $this->pendingTasks !== []) {
            return;
        }

        if ($this->pendingDaemons !== []) {
            if (!$this->stoppingDaemons) {
                $this->stoppingDaemons = true;

                foreach ($this->pendingDaemons as $daemon) {
                    $daemon->cancel();
                }
            }

            return;
        }

        if ($this->failedChildren !== []) {
            foreach ($this->failedChildren as $child) {
                $error = $child->error;
                \assert($error !== null);

                if ($this->error === null) {
                    $this->error = $error;
                } else {
                    addSuppressed($this->error, $error);
                }
            }

            $this->failedChildren = [];
        }

        foreach ($this->waiters as $waiter) {
            $waiter->resume();
        }

        $this->parent?->onChildFinished($this);
    }

    private function onChildFinished(self $child): void
    {
        $id = spl_object_id($child);

        unset($this->pendingTasks[$id], $this->pendingDaemons[$id]);

        if ($child->error !== null) {
            $this->failedChildren[$id] = $child;
        }

        $this->finishIfComplete();
    }
}
