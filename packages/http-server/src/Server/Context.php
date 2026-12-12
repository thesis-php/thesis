<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Thesis\Dispatcher;

/**
 * Server services and values passed to a handler.
 *
 * @api
 */
final readonly class Context
{
    /**
     * @var array<int, mixed>
     * @phpstan-ignore property.uninitializedReadonly (Only a derived context has bindings.)
     */
    private array $values;

    public function __construct(
        public ErrorHandler $errorHandler,
        public Dispatcher $dispatcher,
    ) {}

    /**
     * @template T
     * @param ContextKey<T> $key
     * @param T $value
     */
    public function with(ContextKey $key, mixed $value): self
    {
        $values = $this->values ?? [];
        $values[spl_object_id($key)] = $value;

        $context = new self($this->errorHandler, $this->dispatcher);
        // @phpstan-ignore property.readOnlyAssignNotInConstructor (Initializes the new context before returning it.)
        $context->values = $values;

        return $context;
    }

    /**
     * @template T
     * @param ContextKey<T> $key
     * @return T the bound value, or the key’s default if absent
     */
    public function get(ContextKey $key): mixed
    {
        $id = spl_object_id($key);

        if (!\array_key_exists($id, $this->values ?? [])) {
            return $key->default;
        }

        /** @var T */
        return $this->values[$id];
    }

    /**
     * Returns whether this context has an explicit binding for the key.
     *
     * @param ContextKey<*> $key
     */
    public function has(ContextKey $key): bool
    {
        return \array_key_exists(spl_object_id($key), $this->values ?? []);
    }
}
