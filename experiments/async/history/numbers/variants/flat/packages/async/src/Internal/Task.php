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
        $root = \Fiber::getCurrent() === null && self::$home === null;
        if ($root) {
            self::$home = new TaskTable();
        }
        try {
            $task = $root ? self::createRoot($body, $label, null, true) : self::start($body, $label);
            try {
                return $task->await();
            } finally {
                $task->cancelAndJoinIfRunning();
            }
        } finally {
            if ($root) {
                self::detach();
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
            ?? self::createRoot($body, $label, $limit);
    }

    public static function current(): ?self
    {
        $fiber = \Fiber::getCurrent();

        $task = $fiber === null ? null : (TASKS[$fiber] ?? null);
        return \is_int($task) ? self::materialize($task) : $task;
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
                if (/* @infection-ignore LessThan */ !isset($task->state->deadlines[$task->id]) || $deadline < $task->state->deadlines[$task->id]) {
                    $task->state->deadlines[$task->id] = $deadline;
                }

                $timerId = LOOP->scheduleAt($deadline, $expire);
            }

            // Cancellation already reaches this child through its owner. Only completion should wake the join.
            $task->join(Main::Instance, isset($task->state->parents[$task->id]));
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



    private const int DAEMON = 1, SHIELD = 2, BODY_DONE = 4, REPORTED = 8, EXPLICIT = 16, STOPPING = 32, VOID = 64;
    private static int $serial = 0;
    private static ?TaskTable $home = null;
    private static array $stranded = [];

    private function __construct(private readonly int $id, private ?TaskTable $local) {}

    private TaskTable $state {
        &get {
            if ($this->local !== null) {
                return $this->local;
            }
            return self::$home;
        }
    }

    // Only completed handles own the outcome. A result may reference its own handle.
    private mixed $result = null;
    public private(set) ?\Throwable $error = null {
        get => $this->isDone ? $this->error : ($this->state->errors[$this->id] ?? null);
    }
    private ?Cancelled $cancelled = null;
    private bool $failureWaiter = false;
    public private(set) bool $isDone = false;

    private ?Suspension $suspension {
        get => $this->isDone ? null : ($this->state->wait[$this->id] ?? null);
    }

    private array $joinSuspensions {
        get => $this->isDone ? [] : ($this->state->joins[$this->id] ?? []);
    }

    private static function createRoot(\Closure $body, ?string $label, ?Duration $limit, bool $shared = false): self
    {
        $id = ++self::$serial;
        $task = new self($id, $shared ? null : new TaskTable());
        $task->state->live[$id] = $task;
        $task->state->flags[$id] = 0;
        $task->state->bodies[$id] = $body;
        inheritScopedValues($task);
        LOOP->queue($task);
        Tracer::$active?->taskCreated($task, null, false, $label, $limit);
        return $task;
    }

    private static function materialize(int $id): self
    {
        return self::$home->live[$id] ??= new self($id, null);
    }

    private static function detach(): void
    {
        if (self::$home->live !== []) {
            // A second interruption can break the synchronous join. Keep queued starts
            // alive but remove every other strong static reference to this tree.
            foreach (self::$home->flags as $id => $_) {
                self::materialize($id)->local = self::$home;
            }
            foreach (self::$home->pending as $id => $_) {
                self::$stranded[$id] = self::$home->live[$id];
            }
            foreach (TASKS as $fiber => $value) {
                if (\is_int($value)) {
                    self::$tasks[$fiber] = self::$home->live[$value];
                }
            }
        }
        self::$home = null;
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
        if (\is_int($task) && !isset(self::$home->live[$task])) {
            LOOP->checkpoint();
            if (!isset(self::$home->flags[$task]) || isset(self::$home->live[$task])) {
                self::current()->throwIfCancelledUnlessShielded();
            }
            return;
        }
        if (\is_int($task)) {
            $task = self::$home->live[$task];
        }
        $task?->throwIfCancelledUnlessShielded();
        LOOP->checkpoint();
        $task?->throwIfCancelledUnlessShielded();
    }

    public function remaining(): ?Duration
    {
        if ($this->isDone || !isset($this->state->deadlines[$this->id]) || ($this->state->flags[$this->id] & self::SHIELD)) {
            return null;
        }
        return max(ZERO_DURATION, $this->state->deadlines[$this->id]->sub(LOOP->now()));
    }

    public static function dispatch(int $id): void
    {
        if (isset(self::$stranded[$id])) {
            $task = self::$stranded[$id];
            unset(self::$stranded[$id], $task->state->pending[$id]);
            $task->run();
            return;
        }

        unset(self::$home->pending[$id]);
        if (isset(self::$home->live[$id])) {
            self::$home->live[$id]->run();
            return;
        }

        // A spawn has no group argument and no result. Promotion can happen from
        // another worker (cancellation) as well as from inside the callback.
        $owner = self::$home->live[self::$home->parents[$id]];
        self::$tasks[\Fiber::getCurrent()] = $id;
        try {
            try {
                (self::$home->bodies[$id])();
            } catch (\Throwable $error) {
                self::current()->recordFailure($error);
            } finally {
                unset($owner->state->bodies[$id]);
            }
        } catch (\Throwable $error) {
            self::current()->recordFailure($error);
        } finally {
            try {
                if (isset($owner->state->live[$id])) {
                    SCOPED_VALUES->offsetUnset($owner->state->live[$id]);
                }
            } catch (\Throwable $error) {
                self::current()->recordFailure($error);
            } finally {
                unset(self::$tasks[\Fiber::getCurrent()]);
            }
        }
        if (isset($owner->state->live[$id])) {
            $owner->state->live[$id]->bodyEnded();
        } else {
            unset($owner->state->parents[$id], $owner->state->flags[$id], $owner->state->tasks[$owner->id][$id]);
            $owner->checkFinished();
        }
    }

    public function run(): void
    {
        $id = $this->id;
        self::$tasks[\Fiber::getCurrent()] = $this;
        Tracer::$active?->taskStarted($this);
        try {
            try {
                $this->throwIfCancelled();
                if ($this->state->flags[$id] & self::VOID) {
                    ($this->state->bodies[$id])();
                } else {
                    $result = ($this->state->bodies[$id])($this);
                    if ($result !== null) {
                        $this->state->results[$id] = $result;
                        unset($result);
                    }
                }
            } catch (\Throwable $error) {
                $this->recordFailure($error);
            } finally {
                unset($this->state->bodies[$id]);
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
        if ($this->local === null && Tracer::$active === null && self::$home->flags[$id] === 0
            && isset(self::$home->parents[$id]) && !isset(self::$home->tasks[$id]) && !isset(self::$home->daemons[$id])
            && !isset(self::$home->joins[$id]) && !isset(self::$home->errors[$id]) && !isset(self::$home->cancel[$id])
            && !isset(self::$home->deadlines[$id])) {
            $p = self::$home->parents[$id];
            $this->result = self::$home->results[$id] ?? null;
            $this->isDone = true;
            unset(self::$home->results[$id], self::$home->parents[$id], self::$home->flags[$id],
                self::$home->live[$id], self::$home->tasks[$p][$id]);
            if ((self::$home->flags[$p] & self::BODY_DONE) && empty(self::$home->tasks[$p])) {
                self::$home->live[$p]->finishAfterTasks();
            }
            return;
        }
        $this->bodyEnded();
    }

    private function bodyEnded(): void
    {
        $this->state->flags[$this->id] |= self::BODY_DONE;
        Tracer::$active?->taskBodyEnded($this, $this->state->errors[$this->id] ?? null);
        if (empty($this->state->tasks[$this->id])) {
            $this->finishAfterTasks();
        }
    }

    public function isCancellation(\Throwable $error): bool
    {
        return $error === ($this->isDone ? $this->cancelled : ($this->state->cancel[$this->id] ?? null));
    }

    private function recordFailure(\Throwable $error): void
    {
        if ($this->isCancellation($error)) {
            return;
        }
        $id = $this->id;
        if (!isset($this->state->errors[$id])) {
            $this->state->errors[$id] = $error;
            $this->reportFailureToParent();
        } else {
            $this->state->errors[$id] = combineFailures($this->state->errors[$id], $error);
        }
    }

    private function parent(): ?self
    {
        return $this->isDone ? null : ($this->state->live[$this->state->parents[$this->id] ?? 0] ?? null);
    }

    private function reportFailureToParent(): void
    {
        $parent = $this->parent();
        if ($parent === null || ($this->state->flags[$this->id] & self::REPORTED)) {
            return;
        }
        if (isset($this->state->joins[$this->id]['parent'])) {
            $this->failureWaiter = true;
            return;
        }
        $this->cancelParentOnFailure($parent);
    }

    private function cancelParentOnFailure(self $parent): void
    {
        if (!$this->isDone) {
            $this->state->flags[$this->id] |= self::REPORTED;
        }
        $parent->requestCancellation(CancelCause::ChildFailure, $this);
        $parent->reportFailureToParent();
    }

    public function cancel(): void
    {
        $this->cancelExplicitly(CancelCause::Handle, self::current());
    }

    public function cancelChildren(): void
    {
        $this->stop(CancelCause::CancelChildren, self::current(), true);
    }

    public function cancelChildrenForCleanup(): void
    {
        $this->stop(CancelCause::CancelChildren, self::current());
    }

    private function stop(CancelCause $cause, ?self $by, bool $explicit = false): void
    {
        $id = $this->id;
        if ($this->isDone || ($this->state->flags[$id] & self::STOPPING)) {
            return;
        }
        $this->state->flags[$id] |= self::STOPPING;
        foreach ([$this->state->tasks[$id] ?? [], $this->state->daemons[$id] ?? []] as $set) {
            foreach ($set as $child => $_) {
                $task = $this->state->live[$child] ?? self::materialize($child);
                if ($explicit) {
                    $task->cancelExplicitly($cause, $by);
                } else {
                    $task->requestCancellation($cause, $by);
                }
            }
        }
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
        if ($this->isDone) {
            return $body();
        }
        $previous = $this->state->flags[$this->id] & self::SHIELD;

        $this->state->flags[$this->id] |= self::SHIELD;

        try {
            return $body();
        } finally {
            if (!$previous) {
                $this->state->flags[$this->id] &= ~self::SHIELD;
            }
        }
    }

    public function await(): mixed
    {
        $scope = scope();

        // Fast path when awaiting a batch: later tasks may already have finished successfully.
        if ($this->isDone && $this->error === null && $this->cancelled === null) {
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

        if ($this->cancelled !== null) {
            throw new TaskCancelled($this->cancelled);
        }

        /** @var T */
        return $this->result;
    }

    public function task(callable $body, ?string $label = null): self
    {
        $p = $this->id;
        if ($this->local !== null || $this->isDone || Tracer::$active !== null || \count(SCOPED_VALUES)
            || isset(self::$home->cancel[$p]) || (self::$home->flags[$p] & self::BODY_DONE)) {
            return $this->startChild($body(...), false, $label);
        }
        $id = ++self::$serial;
        self::$home->parents[$id] = $p;
        self::$home->flags[$id] = 0;
        self::$home->bodies[$id] = $body(...);
        if (isset(self::$home->deadlines[$p])) {
            self::$home->deadlines[$id] = self::$home->deadlines[$p];
        }
        self::$home->flags[$p] &= ~self::STOPPING;
        self::$home->tasks[$p][$id] = self::$home->pending[$id] = true;
        $child = self::$home->live[$id] = new self($id, null);
        LOOP->queue(-$id);
        return $child;
    }

    public function daemon(callable $body, ?string $label = null): self
    {
        return $this->startChild($body(...), true, $label);
    }

    public function spawn(callable $body, ?string $label = null): void
    {
        $p = $this->id;
        if ($this->local !== null || $this->isDone || Tracer::$active !== null || \count(SCOPED_VALUES)
            || isset(self::$home->cancel[$p]) || (self::$home->flags[$p] & self::BODY_DONE)) {
            $this->startChild($body(...), false, $label, null, true);
            return;
        }
        $id = ++self::$serial;
        self::$home->parents[$id] = $p;
        self::$home->flags[$id] = self::VOID;
        self::$home->bodies[$id] = $body(...);
        if (isset(self::$home->deadlines[$p])) {
            self::$home->deadlines[$id] = self::$home->deadlines[$p];
        }
        self::$home->flags[$p] &= ~self::STOPPING;
        self::$home->tasks[$p][$id] = self::$home->pending[$id] = true;
        LOOP->queue(-$id);
    }

    private function startChild(\Closure $body, bool $daemon, ?string $label, ?Duration $limit = null, bool $void = false): ?self
    {
        $p = $this->id;
        if ($this->isDone) {
            throw new \LogicException('The group has finished.');
        }
        if (isset($this->state->cancel[$p])) {
            self::current()?->throwIfCancelled();
            throw new TaskCancelled($this->state->cancel[$p]);
        }
        if (($this->state->flags[$p] & self::BODY_DONE) && empty($this->state->tasks[$p])) {
            throw new \LogicException('Cannot start a child after the group body and all non-daemon children have finished.');
        }
        $id = ++self::$serial;
        $this->state->parents[$id] = $p;
        $this->state->flags[$id] = $daemon ? self::DAEMON : ($void ? self::VOID : 0);
        $this->state->bodies[$id] = $body;
        if (isset($this->state->deadlines[$p])) {
            $this->state->deadlines[$id] = $this->state->deadlines[$p];
        }
        $child = null;
        if (!$void || $this->local !== null || Tracer::$active !== null || \count(SCOPED_VALUES)) {
            $child = $this->state->live[$id] = new self($id, $this->local);
            inheritScopedValues($child);
        }
        if ($this->local !== null) {
            LOOP->queue($child);
        } else {
            self::$home->pending[$id] = true;
            LOOP->queue(-$id);
        }
        Tracer::$active?->taskCreated($child, $this, $daemon, $label, $limit);
        $this->state->flags[$p] &= ~self::STOPPING;
        if ($daemon) {
            $this->state->daemons[$p][$id] = true;
        } else {
            $this->state->tasks[$p][$id] = true;
        }
        return $child;
    }

    public function waitFor(Suspension $suspension): void
    {
        if (($this->state->flags[$this->id] & self::SHIELD)) {
            $suspension->suspend();

            return;
        }

        $this->throwIfCancelled();
        $this->state->wait[$this->id] = $suspension;

        try {
            $suspension->suspend();
            $this->throwIfCancelled();
        } finally {
            unset($this->state->wait[$this->id]);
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
        $parent = $awaitedByParent ? $this->parent() : null;
        $this->state->joins[$this->id][$key] = $awaitedByParent && $scope instanceof self && !($scope->state->flags[$scope->id] & self::SHIELD)
            ? \WeakReference::create($suspension)
            : $suspension;

        try {
            $scope->waitFor($suspension);

            if ($awaitedByParent && $this->failureWaiter) {
                // A deadline joins through cleanup even if its caller has been cancelled.
                $parent->throwIfCancelledUnlessShielded();
                unset($parent->state->failures[$parent->id][$this->id]);
            }
        } catch (\Throwable $error) {
            if ($awaitedByParent && $this->failureWaiter) {
                $this->cancelParentOnFailure($parent);
            }

            throw $error;
        } finally {
            if ($awaitedByParent) {
                $this->failureWaiter = false;
            }

            if (!$this->isDone) {
                unset($this->state->joins[$this->id][$key]);
            }
        }
    }

    /**
     * @throws Cancelled if the task is cancelled outside a shield
     */
    public function throwIfCancelledUnlessShielded(): void
    {
        if ($this->local === null && !isset(self::$home->cancel[$this->id])) {
            return;
        }
        if (!($this->state->flags[$this->id] & self::SHIELD)) {
            $this->throwIfCancelled();
        }
    }


    private function throwIfCancelled(): void
    {
        if (isset($this->state->cancel[$this->id])) {
            throw $this->state->cancel[$this->id];
        }
    }

    public function cancelExplicitly(CancelCause $cause, ?self $by): void
    {
        if (!$this->isDone && !isset($this->state->cancel[$this->id])) {
            if (!($this->state->flags[$this->id] & self::DAEMON)) {
                $this->state->flags[$this->id] |= self::EXPLICIT;
            }
            $this->beginCancellation($cause, $by);
        }
    }

    public function requestCancellation(CancelCause $cause, ?self $by): ?Cancelled
    {
        if ($this->isDone || isset($this->state->cancel[$this->id])) {
            return null;
        }
        return $this->beginCancellation($cause, $by);
    }

    private function beginCancellation(CancelCause $cause, ?self $by): Cancelled
    {
        $id = $this->id;
        $cancel = $this->state->cancel[$id] = $this->state->cancel[$this->state->parents[$id] ?? 0] ?? new Cancelled();
        Tracer::$active?->taskCancellationRequested($this, $cause, $by);
        $this->suspension?->wake();
        $this->stop(CancelCause::Parent, $this);
        return $cancel;
    }

    private function finishAfterTasks(): void
    {
        $id = $this->id;
        if (!empty($this->state->daemons[$id])) {
            $this->stop(CancelCause::DaemonsAfterTasks, $this);
            return;
        }

        foreach ($this->state->failures[$id] ?? [] as $childError) {
            $this->state->errors[$id] = combineFailures($this->state->errors[$id] ?? null, $childError);
        }
        if (isset($this->state->errors[$id]) || isset($this->state->cancel[$id])) {
            try {
                unset($this->state->results[$id]);
            } catch (\Throwable $error) {
                $this->recordFailure($error);
            }
        }
        $outcomeError = $this->state->errors[$id] ?? null;
        $this->cancelled = $this->state->cancel[$id] ?? null;
        if (($this->state->flags[$id] & self::EXPLICIT) && $outcomeError === null && $this->cancelled !== null) {
            $this->recordFailure(new TaskCancelled($this->cancelled));
        }
        $this->result = $this->state->results[$id] ?? null;
        $this->error = $this->state->errors[$id] ?? null;
        $parent = $this->parent();
        $this->isDone = true;
        Tracer::$active?->taskEnded($this, $this->cancelled !== null, $outcomeError);
        foreach ($this->state->joins[$id] ?? [] as $suspension) {
            if ($suspension instanceof \WeakReference) {
                $suspension = $suspension->get();
                \assert($suspension !== null);
            }
            $suspension->wake();
        }
        if ($parent !== null) {
            $p = $parent->id;
            unset($this->state->tasks[$p][$id], $this->state->daemons[$p][$id]);
            if ($this->error !== null) {
                $this->state->failures[$p][$id] = $this->error;
            }
        }
        unset(
            $this->state->live[$id], $this->state->flags[$id], $this->state->parents[$id],
            $this->state->tasks[$id], $this->state->daemons[$id], $this->state->deadlines[$id],
            $this->state->joins[$id], $this->state->failures[$id], $this->state->cancel[$id],
            $this->state->results[$id], $this->state->errors[$id],
        );
        $this->local = null;
        $parent?->checkFinished();
    }

    private function checkFinished(): void
    {
        if (($this->state->flags[$this->id] & self::BODY_DONE) && empty($this->state->tasks[$this->id])) {
            $this->finishAfterTasks();
        }
    }

    private function __clone() {}
}
