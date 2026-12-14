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
     * @var array<int, int|Task>
     */
    private array $tasks = [];

    /**
     * @var array<int, int|Task>
     */
    private array $daemons = [];

    /**
     * @var array<int, Task> in completion order
     */
    private array $unhandledChildFailures = [];

    private bool $isCancellationRequested = false;

    public bool $hasTasks {
        get => $this->tasks !== [];
    }

    public bool $hasDaemons {
        get => $this->daemons !== [];
    }

    private static array $owners = [];
    private static array $live = [];

    public function __construct(private ?int $tree)
    {
        if ($tree !== null) {
            self::$owners[$tree][spl_object_id($this)] = $this;
        }
    }

    public function detach(): void
    {
        if ($this->tree !== null) {
            unset(self::$owners[$this->tree][spl_object_id($this)]);
        }
    }

    // Restore direct ownership on exceptional exit from the synchronous root.
    public static function release(int $tree): void
    {
        foreach (self::$live[$tree] ?? [] as $child) {
            $child->restoreOwnership();
        }
        foreach (self::$owners[$tree] ?? [] as $owner) {
            foreach ($owner->tasks as $id => $_) {
                $owner->tasks[$id] = self::$live[$tree][$id];
            }
            foreach ($owner->daemons as $id => $_) {
                $owner->daemons[$id] = self::$live[$tree][$id];
            }
            $owner->tree = null;
        }
        unset(self::$owners[$tree], self::$live[$tree]);
    }

    public function add(Task $child, bool $daemon): void
    {
        $this->isCancellationRequested = false;

        $id = spl_object_id($child);
        if ($this->tree !== null) {
            self::$live[$this->tree][$id] = $child;
        }

        if ($daemon) {
            $this->daemons[$id] = $this->tree === null ? $child : $id;
        } else {
            $this->tasks[$id] = $this->tree === null ? $child : $id;
        }
    }

    public function remove(Task $child): void
    {
        $id = spl_object_id($child);
        unset($this->tasks[$id], $this->daemons[$id]);

        if ($this->tree !== null) {
            unset(self::$live[$this->tree][$id]);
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

        foreach ($this->tasks as $task) {
            (\is_int($task) ? self::$live[$this->tree][$task] : $task)->cancelExplicitly(CancelCause::CancelChildren, $by);
        }

        foreach ($this->daemons as $daemon) {
            (\is_int($daemon) ? self::$live[$this->tree][$daemon] : $daemon)->cancelExplicitly(CancelCause::CancelChildren, $by);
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

        foreach ($this->tasks as $task) {
            (\is_int($task) ? self::$live[$this->tree][$task] : $task)->requestCancellation($cause, $by);
        }

        foreach ($this->daemons as $daemon) {
            (\is_int($daemon) ? self::$live[$this->tree][$daemon] : $daemon)->requestCancellation($cause, $by);
        }
    }
}
