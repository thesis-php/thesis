<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Thesis\AsyncX\Group;
use Thesis\AsyncX\Task;

/**
 * One node per task. Its body can spawn children through Group, and its caller can await it through Task.
 *
 * @internal
 *
 * @template-covariant T = mixed
 * @implements Task<T>
 */
final class TaskNode implements Task, Group
{
    /**
     * @template R
     * @param callable(Group): R $body
     * @return self<R>
     */
    public static function startRoot(callable $body): self
    {
        return new self($body);
    }

    /**
     * @var T|null
     */
    private mixed $result = null;

    private ?\Throwable $error = null;

    private bool $bodyFinished = false;

    /**
     * @var list<\Fiber<mixed, null, mixed, void>>
     */
    private array $waiters = [];

    /**
     * @var array<int, self>
     */
    private array $pendingChildren = [];

    /**
     * @param callable(Group): T $body
     */
    private function __construct(
        callable $body,
        private readonly ?self $parent = null,
    ) {
        loop()->queueTask(function () use ($body): void {
            try {
                $this->result = $body($this);
            } catch (\Throwable $error) {
                $this->error = $error;
            }

            $this->bodyFinished = true;
            $this->notifyIfComplete();
        });
    }

    public function await(): mixed
    {
        if (!$this->isComplete()) {
            /** @var ?\Fiber<mixed, null, mixed, void> */
            $fiber = \Fiber::getCurrent();

            if ($fiber !== null) {
                $this->waiters[] = $fiber;

                \Fiber::suspend();
            } else {
                loop()->run($this->isComplete(...));
            }
        }

        if ($this->error !== null) {
            throw $this->error;
        }

        /** @var T $result */
        $result = $this->result;

        return $result;
    }

    public function spawn(callable $body): self
    {
        if ($this->isComplete()) {
            throw new \LogicException('The group has finished.');
        }

        $child = new self(static fn() => $body(), $this);
        $this->pendingChildren[spl_object_id($child)] = $child;

        return $child;
    }

    private function isComplete(): bool
    {
        return $this->bodyFinished && $this->pendingChildren === [];
    }

    private function notifyIfComplete(): void
    {
        if (!$this->isComplete()) {
            return;
        }

        foreach ($this->waiters as $waiter) {
            loop()->queue($waiter->resume(...));
        }

        $this->waiters = [];

        if ($this->parent !== null) {
            unset($this->parent->pendingChildren[spl_object_id($this)]);

            $this->parent->error ??= $this->error;
            $this->parent->notifyIfComplete();
        }
    }
}
