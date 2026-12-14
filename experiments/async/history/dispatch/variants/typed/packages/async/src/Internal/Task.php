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
final class Task implements TaskI, Group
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

        try {
            return $task->await();
        } finally {
            $task->cancelAndJoinIfRunning();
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
            $task->join(LOOP, $task->parent !== null);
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

    /**
     * The synchronous join owns the parked workers of this tree.
     *
     * @var ?\WeakReference<\SplObjectStorage<Suspension|Task, Steps|\Fiber<*, *, *, *>>>
     */
    private ?\WeakReference $workers = null;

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

    private bool $reportCancellation = false;

    private ?self $failureWaiter = null;

    private bool $reportedToParent = false;

    private bool $isShielded = false;

    private bool $isBodyFinished = false;

    public private(set) bool $isDone = false;

    /**
     * @var null|Steps|(\Closure(Group): T)
     */
    private null|\Closure|Steps $body;

    /**
     * @param \Closure(Group): T $body
     * @param ?self<mixed> $parent
     * @param ?non-empty-string $label
     */
    private function __construct(
        \Closure $body,
        ?self $parent,
        private readonly bool $daemon,
        ?string $label,
        ?Duration $limit,
    ) {
        $this->body = $body;
        $this->parent = $parent === null ? null : \WeakReference::create($parent);
        $this->deadline = $parent?->deadline;
        $this->workers = $parent?->workers;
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
        /** @var ?\Fiber<*, *, *, *> */
        $worker = \Fiber::getCurrent();
        \assert($worker !== null);
        self::$tasks[$worker] = $this;
        unset($worker);

        // Only the running worker needs the closure and the objects it captures.
        $body = $this->body;

        if ($body === null && $this->suspension !== null) {
            \assert($this->workers?->get() !== null);
            $body = $this->workers->get()[$this];
            \assert($body instanceof Steps);
            unset($this->workers->get()[$this]);
        }
        \assert($body !== null);
        $this->body = null;
        $wait = null;

        try {
            try {
                if ($body instanceof Steps) {
                    $this->suspension = null;
                    Tracer::$active?->taskResumed();
                    $wait = $this->cancellation === null
                        ? $body->body->send(null)
                        : $body->body->throw($this->cancellation);
                } else {
                    Tracer::$active?->taskStarted($this);
                    $this->throwIfCancelled();
                    $result = $body($this);

                    if ($result instanceof Steps) {
                        $body = $result;
                        $wait = $body->body->current();
                    } else {
                        $this->result = $result;
                    }
                    unset($result);
                }

                if ($body instanceof Steps) {
                    if ($body->body->valid()) {
                        if (!$wait instanceof Suspension || $this->isShielded) {
                            throw new \LogicException('A task step must yield a suspension outside a shield.');
                        }

                        $this->suspension = $wait;

                        if ($this->workers?->get() === null) {
                            $this->body = $body;
                        } else {
                            $this->workers->get()[$this] = $body;
                        }
                        $wait->park($this);

                        if ($this->cancellation !== null) {
                            $wait->wake();
                        }
                        Tracer::$active?->taskSuspended(null);

                        return;
                    }
                    $this->result = $body->body->getReturn();
                }
            } catch (\Throwable $error) {
                $this->recordFailure($error);
            } finally {
                // A destructor owned by the body can suspend or fail before the task completes.
                unset($body);
            }
        } catch (\Throwable $error) {
            $this->recordFailure($error);
        } finally {
            try {
                if ($this->suspension === null && \count(SCOPED_VALUES) !== 0) {
                    SCOPED_VALUES->offsetUnset($this);
                }
            } catch (\Throwable $error) {
                $this->recordFailure($error);
            } finally {
                unset(self::$tasks[\Fiber::getCurrent()]);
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
        $this->requestCancellation(CancelCause::Handle, self::current(), explicit: true);
    }

    public function cancelChildren(): void
    {
        $this->children?->requestCancellation(CancelCause::CancelChildren, self::current(), explicit: true);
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

        $this->join(LOOP);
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
        $this->children ??= new Children();
        $this->children->add($child, $daemon);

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
            $suspension->suspend($this->workers);
            $this->throwIfCancelled();
        } finally {
            $this->suspension = null;
        }
    }

    private function join(self|Loop $scope, bool $awaitedByParent = false): void
    {
        if ($this->isDone) {
            return;
        }

        if (\Fiber::getCurrent() === null) {
            if ($this->parent !== null || $this->workers !== null || $this->body === null) {
                LOOP->runUntil($this);

                return;
            }

            /** @var \SplObjectStorage<Suspension|Task, Steps|\Fiber<*, *, *, *>> */
            $workers = new \SplObjectStorage();
            $this->workers = \WeakReference::create($workers);

            try {
                LOOP->runUntil($this);
            } finally {
                // An exception from the loop can escape before all children have left.
                foreach ($workers as $wait) {
                    $work = $workers[$wait];

                    if ($wait instanceof self) {
                        \assert($work instanceof Steps);
                        $wait->body = $work;
                    } else {
                        \assert($work instanceof \Fiber);
                        $wait->restore($work);
                    }
                }
            }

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

    /**
     * Returns the cancellation if this request cancelled the task.
     */
    public function requestCancellation(CancelCause $cause, ?self $by, bool $explicit = false): ?Cancelled
    {
        if ($this->cancellation !== null || $this->isDone) {
            return null;
        }

        // Only an explicit cancellation of an ordinary child is reported as a failure.
        $this->reportCancellation = $explicit && !$this->daemon;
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
