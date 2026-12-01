<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Thesis\AsyncX\Internal\Suspension;

/**
 * Runs a callback in its first caller and shares the result or failure with all callers.
 *
 * @api
 * @template-covariant T
 */
final class Once
{
    /**
     * @var null|\Closure(): T
     */
    private ?\Closure $fn;

    /**
     * @var ?T
     */
    private mixed $value = null;

    private ?\Throwable $error = null;

    private bool $running = false;

    /**
     * @var array<int, Suspension>
     */
    private array $waiters = [];

    /**
     * @param callable(): T $fn
     * @param bool $retryOnCancel whether another caller may retry if the callback throws Cancelled
     */
    public function __construct(
        callable $fn,
        private readonly bool $retryOnCancel = false,
    ) {
        $this->fn = $fn(...);
    }

    /**
     * @return T
     * @throws \Throwable if the callback fails
     * @throws Cancelled if this caller is cancelled
     * @throws OnceCancelled if cancellation interrupted the callback in another caller and retries are disabled
     */
    public function await(): mixed
    {
        $caller = Internal\Task::current();
        $caller?->throwIfCancelledUnlessShielded();

        while ($this->running) {
            $waiter = new Suspension($caller);
            $id = spl_object_id($waiter);
            $this->waiters[$id] = $waiter;

            try {
                $waiter->suspend();
            } finally {
                unset($this->waiters[$id]);
            }
        }

        if ($this->fn === null) {
            if ($this->error !== null) {
                throw $this->error;
            }

            /** @var T */
            return $this->value;
        }

        $fn = $this->fn;
        $this->fn = null;
        $this->running = true;

        try {
            return $this->value = $fn();
        } catch (Cancelled $cancelled) {
            if ($this->retryOnCancel) {
                $this->fn = $fn;
            } else {
                $this->error = new OnceCancelled($cancelled);
            }

            throw $cancelled;
        } catch (\Throwable $error) {
            $this->error = $error;

            throw $error;
        } finally {
            $this->running = false;

            foreach ($this->waiters as $waiter) {
                $waiter->wake();
            }

            $this->waiters = [];
        }
    }

    private function __clone() {}
}
