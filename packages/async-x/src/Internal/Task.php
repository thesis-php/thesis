<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Io\Poll\Context;
use Io\Poll\PollException;
use Io\Poll\Watcher;
use Thesis\AsyncX\Cancelled;
use Thesis\AsyncX\Group;
use Thesis\AsyncX\Task as TaskI;
use Thesis\AsyncX\TaskCancelled;
use Thesis\AsyncX\TimedOut;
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

        return $fiber === null ? null : (CURRENT_TASK[$fiber] ?? null);
    }

    /**
     * @template R
     * @param \Closure(Group): R $body
     * @return R
     */
    public static function timeout(Duration $limit, \Closure $body): mixed
    {
        $task = self::start($body);

        $expired = false;
        $expire = static function () use ($task, &$expired) {
            $expired = $task->requestCancellation();
        };

        $cancelTimer = null;

        try {
            if ($limit <= ZERO) {
                $expire();
            } else {
                $cancelTimer = Loop::get()->watchTimer($limit, $expire);
            }

            // Cancellation already reaches this child through its owner. Only completion should wake the join.
            $task->join(Main::Instance);
        } finally {
            if ($cancelTimer !== null) {
                $cancelTimer();
            }

            $task->cancelAndJoinIfRunning();
        }

        $scope = scope();

        if ($expired && $task->error === null) {
            throw new TimedOut(previous: $task->cancellation);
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

    private bool $isShielded = false;

    private bool $isBodyFinished = false;

    private bool $isComplete {
        get => $this->isBodyFinished
            && $this->children?->hasTasks !== true
            && $this->children?->hasDaemons !== true;
    }

    /**
     * @param \Closure(Group): T $body
     */
    private function __construct(
        private \Closure $body,
        private ?self $parent,
    ) {
        $this->loop = $parent->loop ?? Loop::get();
        $this->loop->queue($this);
    }

    public function belongsTo(Loop $loop): bool
    {
        return $this->loop === $loop;
    }

    public function run(): void
    {
        $body = $this->body;
        unset($this->body);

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
    }

    public function cancel(): void
    {
        $this->requestCancellation();
    }

    private function cancelAndJoinIfRunning(): void
    {
        if ($this->isComplete) {
            return;
        }

        $this->cancel();

        $loop = Loop::get();

        while (true) {
            $previousDeadlock = $loop->reportedDeadlock;

            try {
                $this->join(Main::Instance);

                return;
            } catch (\Throwable $error) {
                // A signal handler in {main} can interrupt the join just like Fiber::throw().
                if ($loop->reportedDeadlock !== $previousDeadlock && $loop->reportedDeadlock?->get() === $error) {
                    throw $error;
                }

                if (\Fiber::getCurrent() === null
                    && $error instanceof PollException
                    && \in_array($error->getTrace()[0]['class'] ?? null, [Context::class, Watcher::class], strict: true)
                ) {
                    throw $error;
                }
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

        $suspension = new Suspension();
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
        if ($this->cancellation !== null || $this->isComplete) {
            return false;
        }

        $this->cancellation = $this->parent->cancellation ?? new Cancelled();
        $this->suspension?->wake();

        $this->children?->cancel();

        return true;
    }

    private function finishIfComplete(): void
    {
        if (!$this->isBodyFinished || $this->children?->hasTasks === true) {
            return;
        }

        if ($this->children?->hasDaemons === true) {
            $this->children->cancelDaemons();

            return;
        }

        if ($this->children !== null) {
            $this->error = $this->children->collectFailures($this->error);
        }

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
        $this->finishIfComplete();
    }

    private function __clone() {}
}
