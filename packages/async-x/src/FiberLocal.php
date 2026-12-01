<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use function Thesis\AsyncX\Internal\fiberKey;
use const Thesis\AsyncX\Internal\NULL_SENTINEL;

/**
 * Binds a value in the calling fiber or {main} for the duration of a callback.
 *
 * @api
 * @template T
 */
final readonly class FiberLocal
{
    /**
     * @var \WeakMap<\Fiber<*, *, *, *>, mixed>
     */
    private \WeakMap $values;

    /**
     * @param T $default
     */
    public function __construct(
        private mixed $default = null,
    ) {
        $this->values = new \WeakMap();
    }

    public function isset(): bool
    {
        return isset($this->values[fiberKey()]);
    }

    /**
     * @return T the current value, or the default if unbound
     */
    public function get(): mixed
    {
        $value = $this->values[fiberKey()] ?? null;

        return match ($value) {
            null => $this->default,
            NULL_SENTINEL => null,
            default => $value,
        };
    }

    /**
     * Binds $value until $fn returns or throws.
     *
     * @template R
     * @param T $value
     * @param callable(): R $fn
     * @return R
     */
    public function with(mixed $value, callable $fn): mixed
    {
        $previous = $this->values[fiberKey()] ?? null;

        $this->values[fiberKey()] = $value ?? NULL_SENTINEL;

        try {
            return $fn();
        } finally {
            if ($previous === null) {
                unset($this->values[fiberKey()]);
            } else {
                $this->values[fiberKey()] = $previous;
            }
        }
    }

    public function __clone()
    {
        $this->values = new \WeakMap();
    }
}
