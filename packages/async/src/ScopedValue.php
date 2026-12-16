<?php

declare(strict_types=1);

namespace Thesis\Async;

use function Thesis\Async\Internal\scopedValueKey;
use const Thesis\Async\Internal\NULL_SENTINEL;
use const Thesis\Async\Internal\SCOPED_VALUES;

/**
 * Binds a value for a callback and the tasks it starts.
 *
 * @api
 * @template T
 */
final readonly class ScopedValue
{
    /**
     * @param T $default
     */
    public function __construct(
        private mixed $default = null,
    ) {}

    public function isset(): bool
    {
        return isset(SCOPED_VALUES[scopedValueKey()][$this]);
    }

    /**
     * @return T the current value, or the default if unbound
     */
    public function get(): mixed
    {
        $value = SCOPED_VALUES[scopedValueKey()][$this] ?? null;

        return match ($value) {
            null => $this->default,
            NULL_SENTINEL => null,
            default => $value,
        };
    }

    /**
     * Binds $value until $fn returns or throws.
     * If $fn throws, the binding is restored before the exception reaches the caller.
     *
     * @template R
     * @param T $value
     * @param callable(): R $fn
     * @param-immediately-invoked-callable $fn
     * @return R
     */
    public function with(mixed $value, callable $fn): mixed
    {
        $values = SCOPED_VALUES;
        $previous = $values[scopedValueKey()] ?? null;

        /** @var \WeakMap<self<*>, mixed> $bindings */
        $bindings = $previous === null ? new \WeakMap() : clone $previous;
        $bindings[$this] = $value ?? NULL_SENTINEL;
        $values[scopedValueKey()] = $bindings;

        try {
            return $fn();
        } finally {
            if ($previous === null) {
                unset($values[scopedValueKey()]);
            } else {
                $values[scopedValueKey()] = $previous;
            }
        }
    }
}
