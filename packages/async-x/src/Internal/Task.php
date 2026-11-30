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
     * @param \Closure(Group): R $body
     * @return self<R>
     */
    public static function start(\Closure $body): self
    {
        $parent = self::current();

        return $parent?->task($body) ?? new self($body, null);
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

        // Cancellation already reaches this child through its owner. Only completion should wake the join.
        $suspension = new Suspension();
        $id = spl_object_id($suspension);
        $task->waiters[$id] = $suspension;

        $disarm = null;

        try {
            if ($limit <= ZERO) {
                $expire();
            } else {
                $disarm = LOOP->watchTimer($limit, $expire);
            }

            $suspension->suspend();
        } finally {
            if ($disarm !== null) {
                $disarm();
            }

            unset($task->waiters[$id]);

            $task->cancelAndJoinIfRunning();
        }

        self::current()?->throwIfCancelledUnlessShielded();

        if ($expired && $task->error === null) {
            throw new TimedOut(previous: $task->cancellation);
        }

        return $task->outcome();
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
     * @param Duration|self|(\Closure(Suspension): void) $waitFor
     * @throws Cancelled if the caller is cancelled before or after the wait, unless shielded
     */
    public static function wait(\Closure|Duration|self $waitFor): void
    {
        $caller = self::current();
        $caller?->throwIfCancelledUnlessShielded();

        $suspension = new Suspension();

        if ($caller !== null && !$caller->isShielded) {
            $caller->suspension = $suspension;
        }

        $disarm = null;

        try {
            if ($waitFor instanceof Duration) {
                $disarm = LOOP->watchTimer($waitFor, $suspension);
                $suspension->suspend();
            } elseif ($waitFor instanceof self) {
                $waitFor->join($suspension);
            } else {
                $waitFor($suspension);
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
     * @var array<int, self> unfinished children started by task()
     */
    private array $tasks = [];

    /**
     * @var array<int, self>
     */
    private array $daemons = [];

    private bool $isComplete {
        get => $this->isBodyFinished && $this->tasks === [] && $this->daemons === [];
    }

    /**
     * @var array<int, self> in completion order, until the parent awaits the child or finishes
     */
    private array $failedChildren = [];

    /**
     * @param \Closure(Group): T $body
     */
    private function __construct(
        private \Closure $body,
        private ?self $parent,
    ) {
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

    public function cancelAndJoinIfRunning(): void
    {
        if (!$this->isComplete) {
            $this->cancel();
            shield($this->waitForCompletion(...));
        }
    }

    /**
     * @template R
     * @param \Closure(): R $body
     * @return R
     */
    public function shield(\Closure $body): mixed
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
        $task = $this->startChild($body(...));
        $this->tasks[spl_object_id($task)] = $task;

        return $task;
    }

    public function daemon(callable $body): self
    {
        $daemon = $this->startChild($body(...));
        $this->daemons[spl_object_id($daemon)] = $daemon;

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

    private function join(Suspension $suspension): void
    {
        $id = spl_object_id($suspension);
        $this->waiters[$id] = $suspension;

        try {
            $suspension->suspend();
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
        $this->suspension?->wake();

        foreach ($this->tasks as $task) {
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

        foreach ($this->daemons as $daemon) {
            $daemon->cancel();
        }
    }

    private function finishIfComplete(): void
    {
        if (!$this->isBodyFinished || $this->tasks !== []) {
            return;
        }

        if ($this->daemons !== []) {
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

        foreach ($this->waiters as $suspension) {
            $suspension->wake();
        }

        $this->parent?->onChildFinished($this);
        $this->parent = null;
    }

    private function onChildFinished(self $child): void
    {
        $id = spl_object_id($child);

        unset($this->tasks[$id], $this->daemons[$id]);

        if ($child->error !== null) {
            $this->failedChildren[$id] = $child;
        }

        $this->finishIfComplete();
    }
}
