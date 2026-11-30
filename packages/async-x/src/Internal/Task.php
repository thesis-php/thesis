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

    /**
     * @template R
     * @param callable(Group): R $body
     * @return R
     */
    public static function timeout(Duration $limit, callable $body): mixed
    {
        $operation = self::start($body);
        $expired = false;
        $expire = static function () use ($operation, &$expired) {
            $expired = $operation->requestCancellation();
        };

        // Cancellation already reaches this child through its owner. Only completion should wake the join.
        $wait = new Suspension();
        $id = spl_object_id($wait);
        $operation->waiters[$id] = $wait;

        $disarm = null;

        try {
            if ($limit <= ZERO) {
                $expire();
            } else {
                $disarm = LOOP->watchTimer($limit, $expire);
            }

            $wait->suspend();
        } finally {
            if ($disarm !== null) {
                $disarm();
            }

            unset($operation->waiters[$id]);

            if (!$operation->isComplete) {
                $operation->cancel();
                shield($operation->waitForCompletion(...));
            }
        }

        self::current()?->throwIfCancelledUnlessShielded();

        if ($expired && $operation->error === null) {
            throw new TimedOut(previous: $operation->cancellation);
        }

        return $operation->outcome();
    }

    public static function current(): ?self
    {
        $fiber = \Fiber::getCurrent();

        return $fiber === null ? null : (CURRENT_TASK[$fiber] ?? null);
    }

    /**
     * Waits for a duration, another task, or a custom wake. A custom wait arranges a wake, suspends through
     * the supplied suspension and releases its registration in finally.
     *
     * @param Duration|self|(callable(Suspension): void) $operation
     * @throws Cancelled if the caller is cancelled before or after the wait, unless shielded
     */
    public static function wait(callable|Duration|self $operation): void
    {
        $caller = self::current();
        $caller?->throwIfCancelledUnlessShielded();

        $wait = new Suspension();

        if ($caller !== null && !$caller->isShielded) {
            $caller->suspension = $wait;
        }

        $disarm = null;

        try {
            if ($operation instanceof Duration) {
                $disarm = LOOP->watchTimer($operation, $wait->resume(...));
                $wait->suspend();
            } elseif ($operation instanceof self) {
                $operation->join($wait);
            } else {
                $operation($wait);
            }

            $caller?->throwIfCancelledUnlessShielded();
        } finally {
            if ($disarm !== null) {
                $disarm();
            }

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
     * @var \Closure(Group): T
     */
    private \Closure $body;

    /**
     * @param callable(Group): T $body
     */
    private function __construct(
        callable $body,
        private ?self $parent,
    ) {
        $this->body = $body(...);
        LOOP->queue($this);
    }

    private function __clone() {}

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

        return $this->outcome();
    }

    /**
     * @return T
     */
    private function outcome(): mixed
    {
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

        self::wait($this);
    }

    private function join(Suspension $wait): void
    {
        $id = spl_object_id($wait);
        $this->waiters[$id] = $wait;

        try {
            $wait->suspend();
        } finally {
            unset($this->waiters[$id]);
        }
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
