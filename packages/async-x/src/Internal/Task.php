<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Thesis\AsyncX\Cancelled;
use Thesis\AsyncX\Group;
use Thesis\AsyncX\Task as TaskI;
use Thesis\AsyncX\TaskCancelled;
use Time\Duration;
use const Thesis\Time\ZERO;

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
     * @param \Closure(Group): R $body
     * @return R
     */
    public static function async(\Closure $body): mixed
    {
        $task = self::start($body);

        try {
            return $task->await();
        } finally {
            $task->cancelAndJoinIfRunning();
        }
    }

    /**
     * @template R
     * @param \Closure(Group): R $body
     * @return self<R>
     */
    private static function start(\Closure $body): self
    {
        return self::current()?->task($body) ?? new self($body, null);
    }

    public static function current(): ?self
    {
        $fiber = \Fiber::getCurrent();

        return $fiber === null ? null : (TASKS[$fiber] ?? null);
    }

    /**
     * @template R
     * @template D
     * @param \Closure(Group): R $body
     * @param \Closure(?Cancelled): D $onExpiry
     * @return R|D
     */
    public static function timeout(Duration $limit, \Closure $body, \Closure $onExpiry): mixed
    {
        $task = self::start($body);

        $expired = false;
        $expire = static function () use ($task, &$expired) {
            $expired = $task->requestCancellation();
        };

        $loop = Loop::get();
        $timerId = null;

        try {
            if ($limit <= ZERO) {
                $expire();
            } else {
                $timerId = $loop->watchTimer($limit, $expire);
            }

            // Cancellation already reaches this child through its owner. Only completion should wake the join.
            $task->join(Main::Instance);
        } finally {
            if ($timerId !== null) {
                $loop->cancel($timerId);
            }

            $task->cancelAndJoinIfRunning();
        }

        $scope = scope();

        if ($expired && $task->error === null) {
            return $onExpiry($task->cancellation);
        }

        return $task->outcome($scope);
    }

    private ?Loop $loop;

    private ?Suspension $suspension = null;

    /**
     * @var array<int, Suspension>
     */
    private array $joinSuspensions = [];

    private ?Children $children = null;

    /**
     * @var T|null
     */
    private mixed $result = null;

    public private(set) ?\Throwable $error = null;

    private ?Cancelled $cancellation = null;

    private bool $cancellationPropagated = false;

    private bool $isShielded = false;

    private bool $isBodyFinished = false;

    private bool $isComplete = false;

    /**
     * @param \Closure(Group): T $body
     */
    private function __construct(
        private \Closure $body,
        private ?self $parent,
    ) {
        inheritScopedValues($this);
        $this->loop = $parent->loop ?? Loop::get();
        $this->loop->queue($this);
    }

    public function belongsTo(Loop $loop): bool
    {
        return $this->loop === $loop;
    }

    public function run(): void
    {
        $tasks = TASKS;
        $tasks[fiberKey()] = $this;

        try {
            try {
                $this->throwIfCancelled();
                $this->result = ($this->body)($this);
            } catch (\Throwable $error) {
                $this->recordFailure($error);
            } finally {
                // A destructor owned by the body can suspend or fail before the task completes.
                unset($this->body);
            }
        } catch (\Throwable $error) {
            $this->recordFailure($error);
        } finally {
            try {
                SCOPED_VALUES->offsetUnset($this);
            } catch (\Throwable $error) {
                $this->recordFailure($error);
            } finally {
                unset($tasks[fiberKey()]);
            }
        }

        $this->isBodyFinished = true;

        if ($this->children?->hasTasks !== true) {
            $this->finishAfterTasks();
        }
    }

    public function isCancellation(\Throwable $error): bool
    {
        return $error === $this->cancellation;
    }

    private function recordFailure(\Throwable $error): void
    {
        if ($this->isCancellation($error)) {
            return;
        }

        if ($this->error === null) {
            $this->error = $error;
        } else {
            addSuppressed($this->error, $error);
        }
    }

    public function cancel(): void
    {
        $this->requestCancellation();
    }

    private function cancelAndJoinIfRunning(): void
    {
        while (!$this->isComplete) {
            $loop = Loop::get();
            $suspension = \Fiber::getCurrent() === null ? null : new Suspension();

            try {
                $this->cancel();

                if ($this->isComplete) {
                    return;
                }

                if ($suspension !== null) {
                    $this->joinFromFiber(Main::Instance, $suspension);

                    return;
                }

                $failure = $loop->tryRunUntil(fn() => $this->isComplete);
            } catch (\Throwable $error) {
                // A signal handler in {main} can interrupt the join just like Fiber::throw().
                if ($suspension?->failedWith($error) === true || $loop->isReportingDeadlock($error)) {
                    throw $error;
                }

                continue;
            }

            if ($failure !== null) {
                throw $failure;
            }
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

    public function await(): mixed
    {
        $scope = scope();

        // Fast path when awaiting a batch: later tasks may already have finished successfully.
        if ($this->isComplete && $this->error === null && $this->cancellation === null) {
            /** @var T */
            return $this->result;
        }

        $this->join($scope);

        return $this->outcome($scope);
    }

    /**
     * @return T
     */
    private function outcome(Main|self $scope): mixed
    {
        $error = $this->error;

        if ($error !== null) {
            if ($scope instanceof self) {
                $scope->children?->acknowledgeFailure($this);
            }

            throw $error;
        }

        if ($this->cancellation !== null) {
            throw new TaskCancelled($this->cancellation);
        }

        /** @var T */
        return $this->result;
    }

    public function task(callable $body): self
    {
        $task = $this->startChild($body(...));
        $this->children ??= new Children();
        $this->children->addTask($task);

        return $task;
    }

    public function daemon(callable $body): self
    {
        $daemon = $this->startChild($body(...));
        $this->children ??= new Children();
        $this->children->addDaemon($daemon);

        return $daemon;
    }

    /**
     * @template R
     * @param \Closure(Group): R $body
     * @return self<R>
     */
    private function startChild(\Closure $body): self
    {
        if ($this->isComplete) {
            throw new \LogicException('The group has finished.');
        }

        if ($this->cancellation !== null) {
            self::current()?->throwIfCancelled();

            throw new TaskCancelled($this->cancellation);
        }

        if ($this->isBodyFinished && $this->children?->hasTasks !== true) {
            throw new \LogicException(
                'Cannot start a child after the group body and all non-daemon children have finished.',
            );
        }

        return new self($body, $this);
    }

    public function waitFor(Suspension $suspension): void
    {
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

    private function join(Main|self $scope): void
    {
        if ($this->isComplete) {
            return;
        }

        // In {main}, the loop can observe completion directly. An unmanaged fiber still needs a wake.
        if ($scope === Main::Instance && \Fiber::getCurrent() === null) {
            Loop::get()->runUntil(fn() => $this->isComplete);

            return;
        }

        $this->joinFromFiber($scope, new Suspension());
    }

    private function joinFromFiber(Main|self $scope, Suspension $suspension): void
    {
        $this->joinSuspensions[$suspension->id] = $suspension;

        try {
            $scope->waitFor($suspension);
        } finally {
            unset($this->joinSuspensions[$suspension->id]);
        }
    }

    /**
     * @throws Cancelled if the task is cancelled outside a shield
     */
    public function throwIfCancelledUnlessShielded(): void
    {
        if (!$this->isShielded) {
            $this->throwIfCancelled();
        }
    }

    private function throwIfCancelled(): void
    {
        if ($this->cancellation !== null) {
            throw $this->cancellation;
        }
    }

    /**
     * Returns true if this request cancelled the task.
     */
    private function requestCancellation(): bool
    {
        if ($this->cancellationPropagated || $this->isComplete) {
            return false;
        }

        $first = $this->cancellation === null;
        $this->cancellation ??= $this->parent->cancellation ?? new Cancelled();
        $this->suspension?->wake();

        $this->children?->cancel();
        $this->cancellationPropagated = true;

        return $first;
    }

    private function finishAfterTasks(): void
    {
        if ($this->children?->hasDaemons === true) {
            $this->children->cancelDaemons();

            return;
        }

        if ($this->children !== null) {
            $this->error = $this->children->collectFailures($this->error);
            $this->children = null;
        }

        if ($this->error !== null || $this->cancellation !== null) {
            try {
                $this->result = null;
                // @phpstan-ignore catch.neverThrown (Dropping the result can run a throwing destructor.)
            } catch (\Throwable $error) {
                $this->recordFailure($error);
            }
        }

        $this->isComplete = true;

        foreach ($this->joinSuspensions as $suspension) {
            $suspension->wake();
        }

        $this->parent?->onChildFinished($this);
        $this->parent = null;
        $this->loop = null;
    }

    private function onChildFinished(self $child): void
    {
        \assert($this->children !== null);
        $this->children->remove($child);

        if ($this->isBodyFinished && !$this->children->hasTasks) {
            $this->finishAfterTasks();
        }
    }

    private function __clone() {}
}
