<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Thesis\Async\Cancelled;
use Thesis\Async\Event\CancelCause;
use Thesis\Async\Group;
use Thesis\Async\Task as TaskI;
use Thesis\Async\TaskCancelled;
use Time\Duration;
use const Thesis\Time\ZERO_DURATION;

/**
 * One node per task. Its body can spawn children through Group, and its caller can await it through Task.
 *
 * @internal
 *
 * @template-covariant T = mixed
 * @implements TaskI<T>
 */
final class Task implements TaskI, Group, Scope
{
    /**
     * Write directly to the same map that current() reads. Releasing a local copy on each
     * start or finish makes the whole map a possible GC root, including unrelated tasks.
     *
     * @var \WeakMap<\Fiber<*, *, *, *>, Task>
     */
    private static \WeakMap $tasks = TASKS;

    /**
     * @template R
     * @param \Closure(Group): R $body
     * @param ?non-empty-string $label
     * @return R
     */
    public static function async(\Closure $body, ?string $label = null): mixed
    {
        $task = self::start($body, $label);

        $root = \Fiber::getCurrent() === null;
        if ($root) {
            $task->tree = spl_object_id($task);
        }

        try {
            try {
                return $task->await();
            } finally {
                $task->cancelAndJoinIfRunning();
            }
        } finally {
            if ($root) {
                Children::release(spl_object_id($task));
                $task->tree = null;
            }
        }
    }

    /**
     * @template R
     * @param \Closure(Group): R $body
     * @param ?non-empty-string $label
     * @return self<R>
     */
    private static function start(\Closure $body, ?string $label, ?Duration $limit = null): self
    {
        return self::current()?->startChild($body, false, $label, $limit)
            ?? new self($body, null, false, $label, $limit);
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
     * @param \Closure(Cancelled): D $onExpiry
     * @param ?non-empty-string $label
     * @return R|D
     */
    public static function timeout(Duration $limit, \Closure $body, \Closure $onExpiry, ?string $label = null): mixed
    {
        $task = self::start($body, $label, $limit);

        $expiryCancellation = null;
        $expire = static function () use ($task, &$expiryCancellation) {
            $expiryCancellation = $task->requestCancellation(CancelCause::Deadline, null);
        };

        $timerId = null;

        try {
            if ($limit <= ZERO_DURATION) {
                $expire();
            } else {
                $deadline = LOOP->now()->add($limit);

                // Assigning an equal duration preserves the deadline.
                if (/* @infection-ignore LessThan */ $task->deadline === null || $deadline < $task->deadline) {
                    $task->deadline = $deadline;
                }

                $timerId = LOOP->scheduleAt($deadline, $expire);
            }

            // Cancellation already reaches this child through its owner. Only completion should wake the join.
            $task->join(Main::Instance, $task->parent !== null);
        } finally {
            if ($timerId !== null) {
                LOOP->cancel($timerId);
            }

            $task->cancelAndJoinIfRunning();
        }

        self::current()?->throwIfCancelledUnlessShielded();

        if ($expiryCancellation !== null && $task->error === null) {
            return $onExpiry($expiryCancellation);
        }

        return $task->outcome();
    }

    /**
     * The root is held by its caller and each group owns its unfinished children.
     * A strong link back would let GC reach every sibling through a single waiting task.
     *
     * @var ?\WeakReference<self<mixed>>
     */
    private ?\WeakReference $parent;

    private ?Duration $deadline;

    private ?Suspension $suspension = null;

    /**
     * @var array<int|'parent', Suspension|\WeakReference<Suspension>>
     */
    private array $joinSuspensions = [];

    private ?int $tree = null;

    private ?Children $children = null;

    /**
     * @var T|null
     */
    private mixed $result = null;

    public private(set) ?\Throwable $error = null;

    private ?Cancelled $cancellation = null;

    private bool $reportCancellation = false;

    private ?self $failureWaiter = null;

    private bool $reportedToParent = false;

    private bool $isShielded = false;

    private bool $isBodyFinished = false;

    public private(set) bool $isDone = false;

    /**
     * @param \Closure(Group): T $body
     * @param ?self<mixed> $parent
     * @param ?non-empty-string $label
     */
    private function __construct(
        private \Closure $body,
        ?self $parent,
        private readonly bool $daemon,
        ?string $label,
        ?Duration $limit,
    ) {
        $this->parent = $parent === null ? null : \WeakReference::create($parent);
        $this->tree = $parent?->tree;
        $this->deadline = $parent?->deadline;
        inheritScopedValues($this);
        LOOP->queue($this);
        Tracer::$active?->taskCreated($this, $parent, $daemon, $label, $limit);
    }

    public function remaining(): ?Duration
    {
        if ($this->deadline === null || $this->isShielded) {
            return null;
        }

        return max(ZERO_DURATION, $this->deadline->sub(LOOP->now()));
    }

    public function run(): void
    {
        self::$tasks[fiberKey()] = $this;
        Tracer::$active?->taskStarted($this);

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
                unset(self::$tasks[fiberKey()]);
            }
        }

        $this->isBodyFinished = true;
        Tracer::$active?->taskBodyEnded($this, $this->error);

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
            $this->reportFailureToParent();
        } else {
            $this->error = combineFailures($this->error, $error);
        }
    }

    private function reportFailureToParent(): void
    {
        $parent = $this->parent?->get();

        if ($parent === null || $this->reportedToParent) {
            return;
        }

        if (isset($this->joinSuspensions['parent'])) {
            $this->failureWaiter = $parent;

            return;
        }

        $this->cancelParentOnFailure($parent);
    }

    private function cancelParentOnFailure(self $parent): void
    {
        $this->reportedToParent = true;
        $parent->requestCancellation(CancelCause::ChildFailure, $this);
        $parent->reportFailureToParent();
    }

    public function cancel(): void
    {
        $this->cancelExplicitly(CancelCause::Handle, self::current());
    }

    public function cancelChildren(): void
    {
        $this->children?->cancelExplicitly(self::current());
    }

    public function cancelChildrenForCleanup(): void
    {
        // Only a running worker calls this on its owner.
        \assert($this->children !== null);
        $this->children->requestCancellation(CancelCause::CancelChildren, self::current());
    }

    private function cancelAndJoinIfRunning(): void
    {
        if ($this->isDone) {
            // Cancellation and joining both return immediately for a completed task.
            // @infection-ignore ReturnRemoval
            return;
        }

        $this->requestCancellation(CancelCause::Handle, self::current());

        $this->join(Main::Instance);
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
        if ($this->isDone && $this->error === null && $this->cancellation === null) {
            // join() returns immediately and outcome() returns the same successful result.
            // @infection-ignore ReturnRemoval
            /** @var T */
            return $this->result;
        }

        $this->join($scope, $scope === $this->parent?->get());

        return $this->outcome();
    }

    /**
     * @return T
     */
    private function outcome(): mixed
    {
        if ($this->error !== null) {
            throw $this->error;
        }

        if ($this->cancellation !== null) {
            throw new TaskCancelled($this->cancellation);
        }

        /** @var T */
        return $this->result;
    }

    public function task(callable $body, ?string $label = null): self
    {
        return $this->startChild($body(...), false, $label);
    }

    public function daemon(callable $body, ?string $label = null): self
    {
        return $this->startChild($body(...), true, $label);
    }

    /**
     * @template R
     * @param \Closure(Group): R $body
     * @param ?non-empty-string $label
     * @return self<R>
     */
    private function startChild(\Closure $body, bool $daemon, ?string $label, ?Duration $limit = null): self
    {
        if ($this->isDone) {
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

        $child = new self($body, $this, $daemon, $label, $limit);
        $this->children ??= new Children($this->tree);
        $this->children->add($child, $daemon);

        return $child;
    }

    // null for a start, false for a queued checkpoint interrupted before dispatch.
    public private(set) \Fiber|false|null $checkpoint = null;

    public function checkpoint(): void
    {
        $this->throwIfCancelledUnlessShielded();
        if ($this->checkpoint !== null) {
            // An earlier entry can still arrive. Give this wait its own identity.
            $wait = new Suspension();
            LOOP->queue($wait);
            $this->waitFor($wait);

            return;
        }

        $this->checkpoint = \Fiber::getCurrent();
        LOOP->queue($this);
        try {
            Tracer::$active?->taskSuspended(null);
            try {
                \Fiber::suspend();
            } finally {
                Tracer::$active?->taskResumed();
            }
        } finally {
            if ($this->checkpoint !== null) {
                $this->checkpoint = false;
            }
        }
        $this->throwIfCancelledUnlessShielded();
    }

    public function resumeCheckpoint(): void
    {
        $fiber = $this->checkpoint;
        $this->checkpoint = null;
        if ($fiber instanceof \Fiber) {
            $fiber->resume();
        }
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

    private function join(Scope $scope, bool $awaitedByParent = false): void
    {
        if ($this->isDone) {
            return;
        }

        if (\Fiber::getCurrent() === null) {
            // Calling a closure bound to the root task makes its whole tree a possible GC root on every tick.
            LOOP->runUntil($this);

            return;
        }

        $suspension = new Suspension(Tracer::$active === null ? null : $this);
        $key = $awaitedByParent ? 'parent' : $suspension->id;
        // Only an unshielded parent holds this wait in its own suspension slot.
        // A strong link back through its fiber would let GC reach every sibling.
        $this->joinSuspensions[$key] = $awaitedByParent && $scope instanceof self && !$scope->isShielded
            ? \WeakReference::create($suspension)
            : $suspension;

        try {
            $scope->waitFor($suspension);

            if ($awaitedByParent && $this->failureWaiter !== null) {
                // A deadline joins through cleanup even if its caller has been cancelled.
                $this->failureWaiter->throwIfCancelledUnlessShielded();
                // The awaiting parent keeps its children until its body finishes.
                \assert($this->failureWaiter->children !== null);
                $this->failureWaiter->children->acknowledgeFailure($this);
            }
        } catch (\Throwable $error) {
            if ($awaitedByParent && $this->failureWaiter !== null) {
                $this->cancelParentOnFailure($this->failureWaiter);
            }

            throw $error;
        } finally {
            if ($awaitedByParent) {
                $this->failureWaiter = null;
            }

            unset($this->joinSuspensions[$key]);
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

    public function cancelExplicitly(CancelCause $cause, ?self $by): void
    {
        if ($this->cancellation === null && !$this->isDone) {
            $this->reportCancellation = !$this->daemon;
            $this->beginCancellation($cause, $by);
        }
    }

    /**
     * Returns the cancellation if this request cancelled the task.
     */
    public function requestCancellation(CancelCause $cause, ?self $by): ?Cancelled
    {
        if ($this->cancellation !== null || $this->isDone) {
            return null;
        }

        return $this->beginCancellation($cause, $by);
    }

    private function beginCancellation(CancelCause $cause, ?self $by): Cancelled
    {
        $cancellation = $this->cancellation = $this->parent?->get()->cancellation ?? new Cancelled();
        Tracer::$active?->taskCancellationRequested($this, $cause, $by);
        $this->suspension?->wake();
        $this->children?->requestCancellation(CancelCause::Parent, $this);

        return $cancellation;
    }

    private function finishAfterTasks(): void
    {
        if ($this->children?->hasDaemons === true) {
            $this->children->requestCancellation(CancelCause::DaemonsAfterTasks, $this);

            return;
        }

        if ($this->children !== null) {
            $this->error = $this->children->collectFailures($this->error);
            $this->children->detach();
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

        $outcomeError = $this->error;

        if ($this->reportCancellation && $this->error === null && $this->cancellation !== null) {
            $this->recordFailure(new TaskCancelled($this->cancellation));
        }

        $this->isDone = true;
        Tracer::$active?->taskEnded($this, $this->cancellation !== null, $outcomeError);

        foreach ($this->joinSuspensions as $suspension) {
            if ($suspension instanceof \WeakReference) {
                $suspension = $suspension->get();
                \assert($suspension !== null);
            }

            $suspension->wake();
        }

        $this->parent?->get()?->onChildFinished($this);
        $this->parent = null;
        $this->tree = null;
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
