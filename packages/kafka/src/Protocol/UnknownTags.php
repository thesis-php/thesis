<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol;

/**
 * The tagged fields of a flexible version that the generated code does not know, as raw bytes.
 *
 * @api
 * @template-implements \ArrayAccess<int, string>
 * @template-implements \IteratorAggregate<int, string>
 */
final class UnknownTags implements
    \ArrayAccess,
    \Countable,
    \IteratorAggregate
{
    /**
     * @param array<int, string> $tags the raw value of each tag by its number
     */
    public function __construct(
        private array $tags = [],
    ) {}

    /**
     * Calls $callback with each tag and its raw value in the order of the tags.
     *
     * @param callable(int, string): void $callback
     */
    public function each(callable $callback): void
    {
        $ordered = array_keys($this->tags);
        sort($ordered, SORT_NUMERIC);

        foreach ($ordered as $key) {
            // @phpstan-ignore offsetAccess.notFound (The keys come from this tag map.)
            $callback($key, $this->tags[$key]);
        }
    }

    public function count(): int
    {
        return \count($this->tags);
    }

    public function getIterator(): \Traversable
    {
        yield from $this->tags;
    }

    public function offsetExists(mixed $offset): bool
    {
        return \array_key_exists($offset, $this->tags);
    }

    public function offsetGet(mixed $offset): ?string
    {
        return $this->tags[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->tags[(int) $offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->tags[$offset]);
    }
}
