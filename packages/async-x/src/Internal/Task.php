<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Thesis\AsyncX\Cancelled;
use Thesis\AsyncX\Group;
use Thesis\AsyncX\Task as TaskI;
use Thesis\AsyncX\TaskCancelled;
use Thesis\AsyncX\TimedOut;
use Time\Duration;
use function Thesis\AsyncX\shield;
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
     * Runs one wait. The body arranges for the suspension to be resumed, calls suspend() on it,
     * and releases any timer or waiter registration in finally.
     *
     * @param callable(Suspension): void $body
     * @throws Cancelled if the caller is cancelled before the body starts or when it returns, unless shielded
     */
    public static function wait(callable $body): void
    {
        $caller = self::current();
        $caller?->throwIfCancelledUnlessShielded();

        $wait = new Suspension();

        if ($caller !== null && !$caller->isShielded) {
            $caller->suspension = $wait;
        }

        try {
            $body($wait);
            $caller?->throwIfCancelledUnlessShielded();
        } finally {
            if ($caller !== null) {
                $caller->suspension = null;
            }
        }
    }

    /**
     * @var T|null
     */
    private mixed $result = null;

    private ?\Throwable $error = null;

    private ?Cancelled $cancellation = null;

    private ?Suspension $suspension = null;

    private bool $isShielded = false;

    private bool $daemonsCancelled = false;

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

    private bool $isComplete {
        get => $this->isBodyFinished && $this->pendingTasks === [] && $this->pendingDaemons === [];
    }

    /**
     * @var array<int, self> in completion order, until the parent awaits the child or finishes
     */
    private array $failedChildren = [];

    /**
     * @param callable(Group): T $body
     */
    private function __construct(
        callable $body,
        private ?self $parent,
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

    private function __clone() {}

    public function cancel(): void
    {
        $this->requestCancellation();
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
        $this->waitForCompletion();

        if ($this->error !== null) {
            $caller = self::current();

            if ($caller !== null) {
                unset($caller->failedChildren[spl_object_id($this)]);
            }

            throw $this->error;
        }

        if ($this->cancellation !== null) {
            throw new TaskCancelled(previous: $this->cancellation);
        }

        /** @var T */
        return $this->result;
    }

    /**
     * @return T
     */
    public function awaitWithin(Duration $limit): mixed
    {
        $expired = false;
        $expire = function () use (&$expired) {
            $expired = $this->requestCancellation();
        };

        $timer = null;

        try {
            if ($limit <= ZERO) {
                $expire();
            } else {
                $timer = LOOP->delay($limit, $expire);
            }

            // Owner cancellation reaches the child. Join its cleanup before observing it in the caller.
            shield($this->waitForCompletion(...));
        } finally {
            $timer?->cancel();

            if (!$this->isComplete) {
                $this->cancel();
                shield($this->waitForCompletion(...));
            }
        }

        if ($expired && $this->error === null) {
            self::current()?->throwIfCancelledUnlessShielded();

            throw new TimedOut(previous: $this->cancellation);
        }

        return $this->await();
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
        if ($this->isComplete) {
            throw new \LogicException('The group has finished.');
        }

        if ($this->cancellation !== null) {
            self::current()?->throwIfCancelled();

            throw new TaskCancelled(previous: $this->cancellation);
        }

        if ($this->daemonsCancelled) {
            throw new \LogicException('The group is stopping its daemons.');
        }

        return new self($body, $this);
    }

    private function waitForCompletion(): void
    {
        if ($this->isComplete) {
            self::current()?->throwIfCancelledUnlessShielded();

            return;
        }

        self::wait(function (Suspension $wait) {
            $id = spl_object_id($wait);
            $this->waiters[$id] = $wait;

            try {
                $wait->suspend();
            } finally {
                unset($this->waiters[$id]);
            }
        });
    }

    private function throwIfCancelledUnlessShielded(): void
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
        $this->suspension?->resume();

        foreach ($this->pendingTasks as $task) {
            $task->cancel();
        }

        $this->cancelDaemons();

        return true;
    }

    private function cancelDaemons(): void
    {
        if ($this->daemonsCancelled) {
            return;
        }

        $this->daemonsCancelled = true;

        foreach ($this->pendingDaemons as $daemon) {
            $daemon->cancel();
        }
    }

    private function finishIfComplete(): void
    {
        if (!$this->isBodyFinished || $this->pendingTasks !== []) {
            return;
        }

        if ($this->pendingDaemons !== []) {
            $this->cancelDaemons();

            return;
        }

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

        foreach ($this->waiters as $wait) {
            $wait->resume();
        }

        $this->parent?->onChildFinished($this);
        $this->parent = null;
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
