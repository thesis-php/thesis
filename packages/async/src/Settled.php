<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * The value returned or the error thrown by a completed task.
 *
 * @api
 * @template-covariant T
 */
final readonly class Settled
{
    /**
     * @template V
     * @param V $value
     * @return self<V>
     */
    public static function success(mixed $value): self
    {
        return new self($value, null);
    }

    /**
     * @return self<never>
     */
    public static function failure(\Throwable $error): self
    {
        /** @var self<never> */
        return new self(null, $error);
    }

    /**
     * @param ?T $value
     */
    private function __construct(
        public mixed $value,
        public ?\Throwable $error,
    ) {}

    /**
     * @return T
     * @throws \Throwable the task's error if it failed
     */
    public function get(): mixed
    {
        if ($this->error !== null) {
            throw $this->error;
        }

        /** @var T */
        return $this->value;
    }
}
