<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Thesis\AsyncX\Internal\Suspension;
use function Thesis\AsyncX\Internal\scope;

/**
 * Shares a value or failure supplied by a producer with every caller of await().
 *
 * @api
 * @template T
 */
final class Deferred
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
     * @return bool whether this call completed the deferred
     */
    public function complete(mixed $value): bool
    {
        if ($this->isDone) {
            return false;
        }

        $this->value = $value;
        $this->finish();

        return true;
    }

    /**
     * @return bool whether this call completed the deferred
     * @throws \ValueError if $error is Cancelled, which belongs to the cancelled task
     */
    public function fail(\Throwable $error): bool
    {
        if ($error instanceof Cancelled) {
            throw new \ValueError('A deferred cannot deliver Cancelled to other tasks.');
        }

        if ($this->isDone) {
            return false;
        }

        $this->error = $error;
        $this->finish();

        return true;
    }

    /**
     * @return T
     * @throws \Throwable the error supplied to fail()
     * @throws Cancelled if the caller is cancelled, including when the deferred is already complete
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
