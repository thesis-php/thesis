<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Thesis\Async\Cancelled;
use Thesis\Async\Event\CancelCause;
use Thesis\Async\Group;
use Thesis\Async\Settled;
use Thesis\Async\Task as TaskI;
use Thesis\Async\TaskCancelled;
use Thesis\Async\TimedOut;
use Thesis\Suppressed;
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
     * Releasing a local copy on each start or finish makes the whole map a possible GC root,
     * including unrelated tasks.
     *
     * @var \WeakMap<\Fiber<*, *, *, *>, Task>
     */
    private static \WeakMap $tasks;

    /**
     * @template R
     * @param \Closure(Group): R $body
     * @param ?non-empty-string $label
     * @return self<R>
     */
    public static function call(\Closure $body, ?string $label = null): self
    {
        $caller = self::current();
        $task = new self($body, $caller, $label);
        $task->joinCall($caller);

        return $task;
    }

    public static function current(): ?self
    {
        $fiber = \Fiber::getCurrent();

        if ($fiber === null) {
            return null;
        }

        return self::$tasks[$fiber] ?? null;
    }

    /**
     * @return \Generator<int, \Fiber<*, *, *, *>, void, void>
     */
    public static function suspendedFibers(): \Generator
    {
        foreach (self::$tasks ?? [] as $fiber => $_) {
            if ($fiber->isSuspended()) {
                yield $fiber;
            }
        }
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
        $caller = self::current();
        $task = new self($body, $caller, $label, limit: $limit);

        $expiryCancellation = $task->joinCall($caller, $limit);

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
     * @var array<int, Suspension|\WeakReference<Suspension>>
     */
    private array $joinSuspensions = [];

    private ?Children $children = null;

    /**
     * @var T|null
     */
    private mixed $result = null;

    public private(set) ?\Throwable $error = null;

    public private(set) ?Cancelled $cancellation = null;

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
        public private(set) TaskKind $kind = TaskKind::Call,
        ?Duration $limit = null,
    ) {
        $this->body = $body;
        $this->parent = $parent === null ? null : \WeakReference::create($parent);
        $this->deadline = $kind === TaskKind::ShieldedCall ? null : $parent?->deadline;
        $parent?->addChild($this);

        if (\count(SCOPED_VALUES) !== 0) {
            $this->inheritScopedValues();
        }

        if ($kind !== TaskKind::ShieldedCall) {
            LOOP->queue($this);
        }
        Tracer::$active?->taskCreated($this, $parent, $kind === TaskKind::Daemon, $label, $limit);
    }

    private function inheritScopedValues(): void
    {
        $bindings = SCOPED_VALUES[scopedValueKey()] ?? null;

        if ($bindings !== null) {
            SCOPED_VALUES->offsetSet($this, $bindings);
        }
    }

    /**
     * @return T
     */
    public function awaitShield(?self $owner, Duration $limit): mixed
    {
        $expiry = $this->joinCall($owner, $limit);

        if ($expiry !== null && $this->error === null) {
            throw new TimedOut($limit, $expiry);
        }

        return $this->outcome();
    }

    public function task(callable $body, ?string $label = null): self
    {
        return new self($body(...), $this, $label, TaskKind::Child);
    }

    public function daemon(callable $body, ?string $label = null): self
    {
        return new self($body(...), $this, $label, TaskKind::Daemon);
    }

    private function addChild(self $child): void
    {
        if ($this->isDone) {
            throw new \LogicException('The group has finished.');
        }

        if ($this->cancellation !== null && $child->kind !== TaskKind::ShieldedCall) {
            self::current()?->throwIfCancelled();

            throw new TaskCancelled($this->cancellation);
        }

        if (($this->isFailing && $child->kind !== TaskKind::ShieldedCall) || $this->isClosing) {
            throw new \LogicException('Cannot start a child while the group is shutting down.');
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
        self::$tasks ??= new \WeakMap();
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

    private function recordFailure(\Throwable $error): void
    {
        if ($error === $this->cancellation) {
            return;
        }

        $this->error = Suppressed::combine($this->error, $error);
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

        if ($this->kind === TaskKind::Call || $this->kind === TaskKind::ShieldedCall) {
            // A call unwinds its own group and delivers the failure to its caller.
            $this->children?->requestCancellation(CancelCause::Parent, $this);
        } else {
            \assert($this->parent !== null);
            $this->parent->get()?->onChildFailure($this);
        }
    }

    private function onChildFailure(self $child): void
    {
        $this->requestCancellation(CancelCause::ChildFailure, $child);
        $this->reportFailure();
    }

    public function cancel(): void
    {
        $this->requestCancellation(CancelCause::Handle, self::current());
    }

    public function cancelChildren(): void
    {
        $this->children?->requestCancellation(CancelCause::CancelChildren, self::current());
    }

    private function joinCall(?self $caller, ?Duration $limit = null): ?Cancelled
    {
        $timerId = null;
        $expiryCancellation = null;

        try {
            if ($limit !== null) {
                $timerId = $this->armDeadline($limit, function () use (&$expiryCancellation) {
                    $expiryCancellation = $this->requestCancellation(CancelCause::Deadline, null);
                });
            }

            if ($this->kind === TaskKind::ShieldedCall) {
                \assert($caller !== null);
                Tracer::$active?->taskSuspended($this);

                try {
                    $this->run();
                } finally {
                    self::$tasks[fiberKey()] = $caller;
                    Tracer::$active?->taskResumed();
                }

                if (!$this->isDone) {
                    $this->join(LOOP);
                }
            } else {
                // Cancellation reaches an ordinary call through its owner.
                $this->join(LOOP);
                $caller?->throwIfCancelledUnlessShielded();
            }
        } catch (\Throwable $interruption) {
            if ($caller !== null) {
                // The caller can no longer receive this call's error. Cleanup can outlive a second interruption.
                if ($this->kind === TaskKind::ShieldedCall && $this->body !== null) {
                    LOOP->queue($this);
                }
                $this->kind = TaskKind::Child;

                if ($this->isFailing) {
                    $caller->onChildFailure($this);
                }
            }

            throw $interruption;
        } finally {
            if ($timerId !== null) {
                LOOP->cancel($timerId);
            }

            if (!$this->isDone) {
                $this->requestCancellation(CancelCause::Handle, $caller);
                $this->join(LOOP);
            }
        }

        if ($caller !== null && $this->error !== null) {
            \assert($caller->children !== null);
            $caller->children->deliverCallFailure();
        }

        return $expiryCancellation;
    }

    /**
     * @param \Closure(): void $expire
     */
    private function armDeadline(Duration $limit, \Closure $expire): ?string
    {
        if ($limit <= ZERO_DURATION) {
            $expire();

            return null;
        }

        $deadline = LOOP->now()->add($limit);

        // Assigning an equal duration preserves the deadline.
        if (/* @infection-ignore LessThan */ $this->deadline === null || $deadline < $this->deadline) {
            $this->deadline = $deadline;
        }

        return LOOP->scheduleAt($deadline, $expire);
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
            $this->join($scope);
        }

        return $this->outcome();
    }

    /**
     * @return T
     */
    public function outcome(): mixed
    {
        \assert($this->isDone);

        if ($this->error !== null) {
            throw $this->error;
        }

        if ($this->cancellation !== null) {
            throw new TaskCancelled($this->cancellation);
        }

        /** @var T */
        return $this->result;
    }

    /**
     * @return Settled<T>
     * @throws TaskCancelled if the group cancelled this call
     */
    public function settled(): Settled
    {
        \assert($this->isDone);

        return $this->error === null ? Settled::success($this->outcome()) : Settled::failure($this->error);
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

    private function join(self|Loop $scope): void
    {
        if (\Fiber::getCurrent() === null) {
            LOOP->runUntil($this);

            return;
        }

        $suspension = new Suspension();
        // Only an unshielded parent holds this wait in its own suspension slot.
        // A strong link back through its fiber would let GC reach every sibling.
        $borrow = $scope === $this->parent?->get() && !$scope->isShielded;
        $this->joinSuspensions[$suspension->id] = $borrow ? \WeakReference::create($suspension) : $suspension;

        try {
            $scope->waitFor($suspension, $this);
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
     * Returns the cancellation if this request cancelled the task.
     */
    public function requestCancellation(CancelCause $cause, ?self $by): ?Cancelled
    {
        if ($this->cancellation !== null || $this->isDone) {
            return null;
        }

        if ($this->kind === TaskKind::ShieldedCall) {
            if ($cause === CancelCause::Parent || $cause === CancelCause::CancelChildren) {
                return null;
            }

            $cancellation = $this->cancellation = new Cancelled();
        } else {
            $cancellation = $this->cancellation = $this->parent?->get()->cancellation ?? new Cancelled();
        }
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

        if ($this->error !== null) {
            // The failure wins. The cancellation's trace can otherwise retain the whole group.
            $this->cancellation = null;
        }

        $this->isDone = true;
        Tracer::$active?->taskEnded($this, $this->cancellation !== null, $this->error);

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
