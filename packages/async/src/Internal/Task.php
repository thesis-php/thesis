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
        $task = new self($body, self::current(), $label);

        try {
            return $task->await();
        } finally {
            $task->cancelAndJoinIfRunning();
        }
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
        $parent = self::current();
        $task = new self($body, $parent, $label, limit: $limit);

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
            $task->join(LOOP, $parent);
        } finally {
            if ($timerId !== null) {
                LOOP->cancel($timerId);
            }

            $task->cancelAndJoinIfRunning();
        }

        if ($expiryCancellation !== null && $task->error === null) {
            return $onExpiry($expiryCancellation);
        }

        return $task->await();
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

    public bool $isAwaitedByParent {
        get => isset($this->joinSuspensions['parent']);
    }

    private ?Children $children = null;

    /**
     * @var T|null
     */
    private mixed $result = null;

    public private(set) ?\Throwable $error = null;

    private ?Cancelled $cancellation = null;

    private bool $reportCancellation = false;

    // A descendant can fail before this task knows its final error.
    private bool $isFailing = false;

    private bool $isShielded = false;

    private bool $isBodyFinished = false;

    private bool $isClosing {
        get => $this->isBodyFinished && $this->children?->hasTasks !== true;
    }

    public private(set) bool $isDone = false;

    /**
     * @var null|(\Closure(Group): T)
     */
    private ?\Closure $body;

    /**
     * @param \Closure(Group): T $body
     * @param ?self<mixed> $parent
     * @param ?non-empty-string $label
     */
    public function __construct(
        \Closure $body,
        ?self $parent = null,
        ?string $label = null,
        public readonly bool $daemon = false,
        ?Duration $limit = null,
    ) {
        $this->body = $body;
        $this->parent = $parent === null ? null : \WeakReference::create($parent);
        $this->deadline = $parent?->deadline;
        $parent?->addChild($this);
        inheritScopedValues($this);
        LOOP->queue($this);
        Tracer::$active?->taskCreated($this, $parent, $daemon, $label, $limit);
    }

    public function task(callable $body, ?string $label = null): self
    {
        return new self($body(...), $this, $label);
    }

    public function daemon(callable $body, ?string $label = null): self
    {
        return new self($body(...), $this, $label, daemon: true);
    }

    private function addChild(self $child): void
    {
        if ($this->isDone) {
            throw new \LogicException('The group has finished.');
        }

        if ($this->cancellation !== null) {
            self::current()?->throwIfCancelled();

            throw new TaskCancelled($this->cancellation);
        }

        if ($this->isClosing) {
            throw new \LogicException(
                'Cannot start a child after the group body and all non-daemon children have finished.',
            );
        }

        $this->children ??= new Children();
        $this->children->add($child);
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

        // Only the running worker needs the closure and the objects it captures.
        $body = $this->body;
        \assert($body !== null);
        $this->body = null;

        try {
            $this->throwIfCancelled();
            $this->result = $body($this);
        } catch (\Throwable $error) {
            $this->recordFailure($error);
        } finally {
            try {
                unset($body);
                // @phpstan-ignore catch.neverThrown (A destructor captured by the body can suspend or throw.)
            } catch (\Throwable $error) {
                $this->recordFailure($error);
            } finally {
                $this->releaseWorker();
            }
        }

        $this->isBodyFinished = true;
        Tracer::$active?->taskBodyEnded($this, $this->error);
        $this->finishIfReady();
    }

    private function releaseWorker(): void
    {
        try {
            if (\count(SCOPED_VALUES) !== 0) {
                SCOPED_VALUES->offsetUnset($this);
            }
        } catch (\Throwable $error) {
            $this->recordFailure($error);
        } finally {
            unset(self::$tasks[fiberKey()]);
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

        $this->error = combineFailures($this->error, $error);
        $this->reportFailure();
    }

    private function reportFailure(): void
    {
        if ($this->isFailing) {
            // Repeating the same cancellation would only walk the ancestors again.
            // @infection-ignore ReturnRemoval
            return;
        }

        $this->isFailing = true;

        if (!$this->isAwaitedByParent) {
            $this->parent?->get()?->onChildFailure($this);
        }
    }

    private function onChildFailure(self $child): void
    {
        $this->requestCancellation(CancelCause::ChildFailure, $child);
        $this->reportFailure();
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

        if (!$this->isDone) {
            // Only an await that started before the first failure can consume it.
            $parent = !$this->isFailing && $scope === $this->parent?->get() ? $scope : null;
            $this->join($scope, $parent);
        }

        if ($this->error !== null) {
            throw $this->error;
        }

        if ($this->cancellation !== null) {
            throw new TaskCancelled($this->cancellation);
        }

        /** @var T */
        return $this->result;
    }

    public function waitFor(Suspension $suspension, ?self $target = null): void
    {
        if ($this->isShielded) {
            $suspension->suspend($target);

            return;
        }

        $this->throwIfCancelled();
        $this->suspension = $suspension;

        try {
            $suspension->suspend($target, cancellable: true);
            $this->throwIfCancelled();
        } finally {
            $this->suspension = null;
        }
    }

    private function join(self|Loop $scope, ?self $parent = null): void
    {
        if (\Fiber::getCurrent() === null) {
            LOOP->runUntil($this);

            return;
        }

        $suspension = new Suspension();
        $key = $parent === null ? $suspension->id : 'parent';
        // Only an unshielded parent holds this wait in its own suspension slot.
        // A strong link back through its fiber would let GC reach every sibling.
        $this->joinSuspensions[$key] = $scope === $parent && !$parent->isShielded
            ? \WeakReference::create($suspension)
            : $suspension;

        try {
            $scope->waitFor($suspension, $this);

            // A deadline joins through the loop, which does not check the caller's cancellation.
            if ($scope instanceof Loop) {
                $parent?->throwIfCancelledUnlessShielded();
            }
        } catch (\Throwable $error) {
            if ($parent !== null && $this->isFailing) {
                $parent->onChildFailure($this);
            }

            throw $error;
        } finally {
            unset($this->joinSuspensions[$key]);
        }

        if ($parent !== null && $this->isFailing) {
            \assert($parent->children !== null);
            $parent->children->acknowledgeFailure();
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

    private function onChildFinished(self $child): void
    {
        \assert($this->children !== null);
        $this->children->remove($child);
        $this->finishIfReady();
    }

    private function finishIfReady(): void
    {
        if (!$this->isClosing) {
            return;
        }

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

    private function __clone() {}
}
