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

        $root = \Fiber::getCurrent() === null && !self::$indexed;
        if ($root) {
            self::$indexed = true;
            $task->parent = 0;
        }
        try {
            try {
                return $task->await();
            } finally {
                $task->cancelAndJoinIfRunning();
            }
        } finally {
            if ($root) {
                if (self::$owners !== []) {
                    self::detach();
                }
                self::$indexed = false;
                $task->parent = null;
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

        $task = $fiber === null ? null : (TASKS[$fiber] ?? null);
        return \is_int($task) ? self::promote($task) : $task;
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
    private int|\WeakReference|null $parent;
    private static bool $indexed = false;
    private static array $owners = [], $ordinary = [], $services = [];
    private static array $jobs = [], $bodies = [];
    private static int $serial = 0;
    private const int STOPPING = 1, REPORT = 2;
    private int $flags = 0;
    // 0 ordinary, -1 daemon, -2 eager spawn, positive numeric spawn ID.
    private readonly int $role;

    private function parent(): ?self
    {
        return \is_int($this->parent) ? (self::$owners[$this->parent] ?? null) : $this->parent?->get();
    }

    private ?Duration $deadline;

    private ?Suspension $suspension = null;

    /**
     * @var array<int|'parent', Suspension|\WeakReference<Suspension>>
     */
    private array $joinSuspensions = [];

    private ?Children $children = null;

    /**
     * @var T|null
     */
    private mixed $result = null;

    public private(set) ?\Throwable $error = null;

    private ?Cancelled $cancellation = null;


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
        bool $daemon,
        ?string $label,
        ?Duration $limit,
        int $job = 0,
    ) {
        $this->parent = $parent === null ? null : (\is_int($parent->parent) ? spl_object_id($parent) : \WeakReference::create($parent));
        $this->deadline = $parent?->deadline;
        $this->role = $daemon ? -1 : ($job < 0 ? -2 : $job);
        if ($job > 0) {
            return;
        }
        if (\count(SCOPED_VALUES)) {
            inheritScopedValues($this);
        }
        LOOP->queue($this);
        Tracer::$active?->taskCreated($this, $parent, $daemon, $label, $limit);
    }


    // Shared only while the synchronous caller owns the root. Reconstruct direct
    // ownership if a second interruption escapes the cleanup join.
    private static function detach(): void
    {
        foreach (self::$owners as $p => $owner) {
            foreach ([self::$ordinary[$p] ?? [], self::$services[$p] ?? []] as $set) {
                foreach ($set as $key => $child) {
                    if ($key < 0 && isset(self::$jobs[-$key])) {
                        $child = self::promote(-$key);
                        if (!isset(self::$bodies[-$key])) {
                            self::$jobs[-$key] = \WeakReference::create($child);
                        }
                    }
                    $child->parent = \WeakReference::create($owner);
                    $owner->children ??= new Children();
                    $owner->children->add($child, $child->role === -1);
                }
            }
        }
        foreach (TASKS as $fiber => $task) {
            if (\is_int($task)) {
                self::$tasks[$fiber] = self::promote($task);
            }
        }
        self::$ordinary = self::$services = self::$owners = [];
    }

    private static function promote(int $id): self
    {
        $p = self::$jobs[$id];
        if (\is_int($p)) {
            return self::$jobs[$id] = self::$ordinary[$p][-$id] =
                new self(static fn() => null, self::$owners[$p], false, null, null, $id);
        }
        return $p instanceof \WeakReference ? $p->get() : $p;
    }

    public static function dispatch(int $id): void
    {
        $p = self::$jobs[$id];
        $body = self::$bodies[$id];
        unset(self::$bodies[$id]);
        if (!\is_int($p)) {
            unset(self::$jobs[$id]);
            $p->body = $body;
            unset($body);
            $p->run();
            return;
        }

        self::$tasks[\Fiber::getCurrent()] = $id;
        try {
            try {
                $body();
            } catch (\Throwable $error) {
                self::promote($id)->recordFailure($error);
            } finally {
                unset($body);
            }
        } catch (\Throwable $error) {
            self::promote($id)->recordFailure($error);
        } finally {
            try {
                if (\count(SCOPED_VALUES) && !\is_int(self::$jobs[$id])) {
                    SCOPED_VALUES->offsetUnset(self::promote($id));
                }
            } catch (\Throwable $error) {
                self::promote($id)->recordFailure($error);
            } finally {
                $task = \is_int(self::$jobs[$id]) ? null : self::promote($id);
                unset(self::$jobs[$id], self::$tasks[\Fiber::getCurrent()]);
            }
        }

        if ($task === null) {
            unset(self::$ordinary[$p][-$id]);
            if (self::$owners[$p]->isBodyFinished && empty(self::$ordinary[$p])) {
                self::$owners[$p]->finishAfterTasks();
            }
            return;
        }

        $task->isBodyFinished = true;
        Tracer::$active?->taskBodyEnded($task, $task->error);
        if (!$task->hasTasks()) {
            $task->finishAfterTasks();
        }
    }

    public function spawn(callable $body, ?string $label = null): void
    {
        if (!\is_int($this->parent) || Tracer::$active !== null || \count(SCOPED_VALUES)
            || $this->cancellation !== null || $this->isBodyFinished || $this->isDone) {
            $this->startChild($body(...), false, $label, null, -1);
            return;
        }

        $p = spl_object_id($this);
        self::$owners[$p] ??= $this;
        $id = ++self::$serial;
        $this->flags &= ~self::STOPPING;
        self::$ordinary[$p][-$id] = true;
        self::$bodies[$id] = $body(...);
        self::$jobs[$id] = $p;
        LOOP->queue(-$id);
    }

    private function hasTasks(): bool
    {
        return \is_int($this->parent) ? !empty(self::$ordinary[spl_object_id($this)]) : ($this->children?->hasTasks === true);
    }

    private function stop(CancelCause $cause, ?self $by): void
    {
        if (!\is_int($this->parent)) {
            $this->children?->requestCancellation($cause, $by);
            return;
        }
        if ($this->flags & self::STOPPING) {
            return;
        }
        $this->flags |= self::STOPPING;
        $p = spl_object_id($this);
        foreach ([self::$ordinary[$p] ?? [], self::$services[$p] ?? []] as $set) {
            foreach ($set as $key => $child) {
                if ($child === true) {
                    $child = self::promote(-$key);
                }
                $child->requestCancellation($cause, $by);
            }
        }
    }

    public static function yieldWorker(): void
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            LOOP->tick();
            return;
        }
        $task = TASKS[$fiber] ?? null;
        unset($fiber);
        if (\is_int($task)) {
            if (!\is_int(self::$jobs[$task])) {
                self::promote($task)->throwIfCancelledUnlessShielded();
            }
            LOOP->checkpoint();
            if (!\is_int(self::$jobs[$task])) {
                self::promote($task)->throwIfCancelledUnlessShielded();
            }
            return;
        }
        if ($task !== null && $task->cancellation !== null && !$task->isShielded) {
            throw $task->cancellation;
        }
        LOOP->checkpoint();
        if ($task !== null && $task->cancellation !== null && !$task->isShielded) {
            throw $task->cancellation;
        }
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
        self::$tasks[\Fiber::getCurrent()] = $this;
        Tracer::$active?->taskStarted($this);

        try {
            try {
                if ($this->cancellation !== null) {
                    throw $this->cancellation;
                }
                if ($this->role > 0 || $this->role === -2) {
                    ($this->body)();
                } else {
                    $this->result = ($this->body)($this);
                }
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
                if (\count(SCOPED_VALUES)) {
                    SCOPED_VALUES->offsetUnset($this);
                }
            } catch (\Throwable $error) {
                $this->recordFailure($error);
            } finally {
                unset(self::$tasks[\Fiber::getCurrent()]);
            }
        }

        $this->isBodyFinished = true;
        // Leaf with no observers, joins or cleanup. Preserve the completed result
        // on the handle and use exactly the same parent completion condition.
        $p = $this->parent;
        if (\is_int($p) && $p !== 0 && Tracer::$active === null && $this->error === null
            && $this->cancellation === null && $this->joinSuspensions === []
            && !isset(self::$owners[$id = spl_object_id($this)]) && $this->role === 0) {
            $this->isDone = true;
            $this->parent = null;
            unset(self::$ordinary[$p][$id]);
            if (self::$owners[$p]->isBodyFinished && empty(self::$ordinary[$p])) {
                self::$owners[$p]->finishAfterTasks();
            }
            return;
        }
        Tracer::$active?->taskBodyEnded($this, $this->error);

        if (!$this->hasTasks()) {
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
        $parent = $this->parent();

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
        $by = self::current();
        if (!\is_int($this->parent)) {
            $this->children?->cancelExplicitly($by);
            return;
        }
        if ($this->flags & self::STOPPING) {
            return;
        }
        $this->flags |= self::STOPPING;
        $p = spl_object_id($this);
        foreach (self::$ordinary[$p] ?? [] as $key => $child) {
            ($child === true ? self::promote(-$key) : $child)->cancelExplicitly(CancelCause::CancelChildren, $by);
        }
        foreach (self::$services[$p] ?? [] as $child) {
            $child->cancelExplicitly(CancelCause::CancelChildren, $by);
        }
    }

    public function cancelChildrenForCleanup(): void
    {
        // Only a running worker calls this on its owner.
        $this->stop(CancelCause::CancelChildren, self::current());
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

        $this->join($scope, $scope === $this->parent());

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
        if (\is_int($this->parent) && $this->cancellation === null && !$this->isBodyFinished && !$this->isDone) {
            $p = spl_object_id($this);
            self::$owners[$p] ??= $this;
            $this->flags &= ~self::STOPPING;
            $child = new self($body(...), $this, false, $label, null);
            self::$ordinary[$p][spl_object_id($child)] = $child;
            return $child;
        }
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
    private function startChild(\Closure $body, bool $daemon, ?string $label, ?Duration $limit = null, int $job = 0): self
    {
        if ($this->isDone) {
            throw new \LogicException('The group has finished.');
        }

        if ($this->cancellation !== null) {
            self::current()?->throwIfCancelled();

            throw new TaskCancelled($this->cancellation);
        }

        if ($this->isBodyFinished && !$this->hasTasks()) {
            throw new \LogicException(
                'Cannot start a child after the group body and all non-daemon children have finished.',
            );
        }

        $child = new self($body, $this, $daemon, $label, $limit, $job);
        if (\is_int($this->parent)) {
            $p = spl_object_id($this);
            self::$owners[$p] ??= $this;
            $this->flags &= ~self::STOPPING;
            if ($daemon) {
                self::$services[$p][spl_object_id($child)] = $child;
            } else {
                self::$ordinary[$p][spl_object_id($child)] = $child;
            }
        } else {
            $this->children ??= new Children();
            $this->children->add($child, $daemon);
        }

        return $child;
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
            if ($this->role !== -1) {
                $this->flags |= self::REPORT;
            }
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
        $cancellation = $this->cancellation = \is_int($this->parent)
            ? (self::$owners[$this->parent]->cancellation ?? new Cancelled())
            : ($this->parent?->get()->cancellation ?? new Cancelled());
        Tracer::$active?->taskCancellationRequested($this, $cause, $by);
        $this->suspension?->wake();
        if (\is_int($this->parent)) {
            if (isset(self::$owners[spl_object_id($this)])) {
                $this->stop(CancelCause::Parent, $this);
            }
        } else {
            $this->children?->requestCancellation(CancelCause::Parent, $this);
        }

        return $cancellation;
    }

    private function finishAfterTasks(): void
    {
        if (\is_int($this->parent) && isset(self::$owners[$id = spl_object_id($this)])) {
            if (!empty(self::$services[$id])) {
                $this->stop(CancelCause::DaemonsAfterTasks, $this);
                return;
            }
            unset(self::$owners[$id], self::$ordinary[$id], self::$services[$id]);
        } elseif ($this->children?->hasDaemons === true) {
            $this->children->requestCancellation(CancelCause::DaemonsAfterTasks, $this);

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

        $outcomeError = $this->error;

        if (($this->flags & self::REPORT) && $this->error === null && $this->cancellation !== null) {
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

        $p = $this->parent;
        $this->parent = null;
        if (\is_int($p)) {
            if ($p !== 0) {
                if ($this->role === -1) {
                    unset(self::$services[$p][spl_object_id($this)]);
                } else {
                    unset(self::$ordinary[$p][$this->role > 0 ? -$this->role : spl_object_id($this)]);
                }
                if ($this->error !== null) {
                    self::$owners[$p]->children ??= new Children();
                    self::$owners[$p]->children->remove($this);
                }
                if (self::$owners[$p]->isBodyFinished && empty(self::$ordinary[$p])) {
                    self::$owners[$p]->finishAfterTasks();
                }
            }
        } else {
            $p?->get()?->onChildFinished($this);
        }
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
