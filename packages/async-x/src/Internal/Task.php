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
        return new self($body, self::current());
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

    private bool $isBodyFinished = false;

    /**
     * @var array<int, Suspension>
     */
    private array $waiters = [];

    /**
     * @var array<int, self>
     */
    private array $pendingChildren = [];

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
        if ($parent !== null) {
            if ($parent->cancellation !== null) {
                self::current()?->checkCancellation();

                throw new TaskCancelled(previous: $parent->cancellation);
            }

            $parent->pendingChildren[spl_object_id($this)] = $this;
        }

        LOOP->startTask(function () use ($body): void {
            CURRENT_TASK->offsetSet(\Fiber::getCurrent() ?? throw new \LogicException(), $this);

            try {
                $this->checkCancellation();
                $this->result = $body($this);
            } catch (\Throwable $error) {
                if ($error !== $this->cancellation) {
                    $this->error = $error;
                }
            } finally {
                CURRENT_TASK->offsetUnset(\Fiber::getCurrent() ?? throw new \LogicException());
            }

            $this->isBodyFinished = true;
            $this->notifyIfComplete();
        });
    }

    public function cancel(): void
    {
        if ($this->cancellation !== null || $this->isComplete()) {
            return;
        }

        $this->cancellation = $this->parent->cancellation ?? new Cancelled();
        $this->suspension?->resume();

        foreach ($this->pendingChildren as $child) {
            $child->cancel();
        }
    }

    public function suspend(Suspension $suspension): void
    {
        \assert($this === self::current(), 'Only the current task can suspend itself.');

        $this->checkCancellation();
        $this->suspension = $suspension;

        try {
            $suspension->suspend();
            $this->checkCancellation();
        } finally {
            $this->suspension = null;
        }
    }

    public function await(): mixed
    {
        $caller = self::current();

        if (!$this->isComplete()) {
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
        } else {
            $caller?->checkCancellation();
        }

        if ($this->error !== null) {
            if ($this->parent !== null && $caller === $this->parent) {
                unset($this->parent->failedChildren[spl_object_id($this)]);
            }

            throw $this->error;
        }

        if ($this->cancellation !== null) {
            throw new TaskCancelled(previous: $this->cancellation);
        }

        /** @var T $result */
        $result = $this->result;

        return $result;
    }

    public function task(callable $body): self
    {
        if ($this->isComplete()) {
            throw new \LogicException('The group has finished.');
        }

        return new self($body, $this);
    }

    private function checkCancellation(): void
    {
        if ($this->cancellation !== null) {
            throw $this->cancellation;
        }
    }

    private function isComplete(): bool
    {
        return $this->isBodyFinished && $this->pendingChildren === [];
    }

    private function notifyIfComplete(): void
    {
        if (!$this->isComplete()) {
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

        if ($this->parent !== null) {
            unset($this->parent->pendingChildren[spl_object_id($this)]);

            if ($this->error !== null) {
                $this->parent->failedChildren[spl_object_id($this)] = $this;
            }

            $this->parent->notifyIfComplete();
        }
    }
}
