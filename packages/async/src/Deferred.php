<?php

declare(strict_types=1);

namespace Thesis\Async;

use Thesis\Async\Internal\Suspension;
use function Thesis\Async\Internal\scope;

/**
 * Shares a value or failure supplied by a producer with every caller of await().
 *
 * @api
 * @template T
 * @implements Awaitable<T>
 */
final class Deferred implements Awaitable
{
    public private(set) bool $isDone = false;

    /**
     * @var ?T
     */
    private mixed $value = null;

    private ?\Throwable $error = null;

    /**
     * @var array<int, Suspension>
     */
    private array $waiters = [];

    /**
     * @param T $value
     * @throws \LogicException if the deferred is already complete
     */
    public function complete(mixed $value): void
    {
        if ($this->isDone) {
            throw new \LogicException('The deferred is already complete.');
        }

        $this->value = $value;
        $this->finish();
    }

    /**
     * @throws \LogicException if the deferred is already complete
     * @throws \ValueError if $error is Cancelled, which belongs to the cancelled task
     */
    public function fail(\Throwable $error): void
    {
        if ($error instanceof Cancelled) {
            throw new \ValueError('A deferred cannot deliver Cancelled to other tasks.');
        }

        if ($this->isDone) {
            throw new \LogicException('The deferred is already complete.');
        }

        $this->error = $error;
        $this->finish();
    }

    /**
     * @throws \Throwable the error supplied to fail()
     * @throws Cancelled if the caller is cancelled outside a shield, even when the result is ready
     */
    public function await(): mixed
    {
        $scope = scope();

        if (!$this->isDone) {
            $suspension = new Suspension();
            $this->waiters[$suspension->id] = $suspension;

            try {
                $scope->waitFor($suspension);
            } finally {
                unset($this->waiters[$suspension->id]);
            }
        }

        if ($this->error !== null) {
            throw $this->error;
        }

        /** @var T */
        return $this->value;
    }

    private function finish(): void
    {
        $this->isDone = true;

        foreach ($this->waiters as $waiter) {
            $waiter->wake();
        }

        $this->waiters = [];
    }

    private function __clone() {}
}
