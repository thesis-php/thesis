<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Thesis\Async\Event\CancelCause;

/**
 * @internal
 */
final class Children
{
    /**
     * @var array<int, Task>
     */
    private array $tasks = [];

    /**
     * @var array<int, Task>
     */
    private array $daemons = [];

    /**
     * @var array<int, Task> in completion order
     */
    private array $unhandledChildFailures = [];

    private bool $isCancellationRequested = false;

    private static array $owners = [];
    private static array $ordinary = [];
    private static array $services = [];

    private ?int $index = null;

    public function __construct(private ?int $tree)
    {
        if ($tree !== null) {
            $this->index = spl_object_id($this);
            self::$owners[$tree][$this->index] = $this;
            self::$ordinary[$this->index] = self::$services[$this->index] = [];
        }
    }

    public function detach(): void
    {
        if ($this->index !== null) {
            unset(self::$owners[$this->tree][$this->index], self::$ordinary[$this->index], self::$services[$this->index]);
            $this->index = null;
        }
    }

    public static function release(int $tree): void
    {
        foreach (self::$owners[$tree] ?? [] as $id => $owner) {
            $owner->tasks = self::$ordinary[$id];
            $owner->daemons = self::$services[$id];
            foreach ($owner->tasks as $task) {
                $task->restoreOwnership();
            }
            foreach ($owner->daemons as $daemon) {
                $daemon->restoreOwnership();
            }
            $owner->detach();
        }
        unset(self::$owners[$tree]);
    }

    public bool $hasTasks {
        get => $this->index === null ? $this->tasks !== [] : self::$ordinary[$this->index] !== [];
    }

    public bool $hasDaemons {
        get => $this->index === null ? $this->daemons !== [] : self::$services[$this->index] !== [];
    }

    public function add(Task $child, bool $daemon): void
    {
        $this->isCancellationRequested = false;

        if ($this->index !== null) {
            if ($daemon) {
                self::$services[$this->index][spl_object_id($child)] = $child;
            } else {
                self::$ordinary[$this->index][spl_object_id($child)] = $child;
            }

            return;
        }

        if ($daemon) {
            $this->daemons[spl_object_id($child)] = $child;
        } else {
            $this->tasks[spl_object_id($child)] = $child;
        }
    }

    public function remove(Task $child): void
    {
        $id = spl_object_id($child);
        if ($this->index === null) {
            unset($this->tasks[$id], $this->daemons[$id]);
        } else {
            unset(self::$ordinary[$this->index][$id], self::$services[$this->index][$id]);
        }

        if ($child->error !== null) {
            $this->unhandledChildFailures[$id] = $child;
        }
    }

    public function acknowledgeFailure(Task $child): void
    {
        unset($this->unhandledChildFailures[spl_object_id($child)]);
    }

    public function collectFailures(?\Throwable $primary): ?\Throwable
    {
        foreach ($this->unhandledChildFailures as $child) {
            $error = $child->error;
            \assert($error !== null);

            $primary = combineFailures($primary, $error);
        }

        $this->unhandledChildFailures = [];

        return $primary;
    }

    public function cancelExplicitly(?Task $by): void
    {
        if ($this->isCancellationRequested) {
            // Every child already ignores repeated cancellation. Skip a second walk.
            // @infection-ignore ReturnRemoval
            return;
        }

        // The flag only saves another walk through children already cancelled.
        // @infection-ignore TrueValue
        $this->isCancellationRequested = true;

        foreach (($this->index === null ? $this->tasks : self::$ordinary[$this->index]) as $task) {
            $task->cancelExplicitly(CancelCause::CancelChildren, $by);
        }

        foreach (($this->index === null ? $this->daemons : self::$services[$this->index]) as $daemon) {
            $daemon->cancelExplicitly(CancelCause::CancelChildren, $by);
        }
    }

    public function requestCancellation(CancelCause $cause, ?Task $by): void
    {
        if ($this->isCancellationRequested) {
            // Every child already ignores repeated cancellation. Skip a second walk.
            // @infection-ignore ReturnRemoval
            return;
        }

        // The flag only saves another walk through children already cancelled.
        // @infection-ignore TrueValue
        $this->isCancellationRequested = true;

        foreach (($this->index === null ? $this->tasks : self::$ordinary[$this->index]) as $task) {
            $task->requestCancellation($cause, $by);
        }

        foreach (($this->index === null ? $this->daemons : self::$services[$this->index]) as $daemon) {
            $daemon->requestCancellation($cause, $by);
        }
    }
}
