<?php

declare(strict_types=1);

namespace Thesis\Http;

use function Thesis\Http\Internal\isFieldValue;
use function Thesis\Http\Internal\isToken;
use function Thesis\Http\Internal\quote;

/**
 * A `Headers` object holds immutable message headers or trailers. It treats names as case-insensitive
 * and stores them in lowercase, as HTTP/2 requires. A name may have several lines. Iteration yields
 * each name with all its lines, in the order the names were added.
 *
 * A name must be a token, and a value must have no control characters (CR, LF, NUL and the others),
 * so user input cannot add a line to a message. Spaces and tabs around a value are trimmed.
 *
 * @api
 * @phpstan-type HeadersInput array<int|non-empty-string, string|list<string>>|Headers
 * @implements \IteratorAggregate<non-empty-lowercase-string, non-empty-list<string>>
 */
final class Headers implements \IteratorAggregate
{
    /**
     * Builds headers from an array or returns the given Headers object unchanged.
     *
     * @param HeadersInput $headers
     * @throws \ValueError if a header name or value is invalid
     */
    public static function from(array|self $headers): self
    {
        return \is_array($headers) ? new self($headers) : $headers;
    }

    public bool $isEmpty {
        get => $this->lines === [];
    }

    /**
     * PHP turns a numeric name into an int key, whatever the type says.
     *
     * @var array<non-empty-lowercase-string, non-empty-list<string>>
     */
    private readonly array $lines;

    /**
     * @param iterable<int|non-empty-string, string|list<string>> $fields if a name is given twice
     *     (`Accept` and `accept`), the lines of both are kept
     * @throws \ValueError if a name or a value is not valid
     */
    public function __construct(iterable $fields = [])
    {
        if ($fields === []) {
            $this->lines = [];

            return;
        }

        if (\is_array($fields) && \count($fields) === 1) {
            $key = array_key_first($fields);
            $value = $fields[$key];

            if (\is_string($value)) {
                $this->lines = self::single((string) $key, $value);

                return;
            }
        }

        $lines = [];

        foreach ($fields as $name => $values) {
            $name = self::name((string) $name);

            foreach (\is_array($values) ? $values : [$values] as $value) {
                $lines[$name][] = self::value($name, $value);
            }
        }

        $this->lines = $lines;
    }

    /**
     * PHP represents numeric field names as integer keys.
     *
     * @return array<int|non-empty-lowercase-string, non-empty-list<string>>
     */
    public function toArray(): array
    {
        return $this->lines;
    }

    public function has(string $name): bool
    {
        return isset($this->lines[strtolower($name)]);
    }

    /**
     * `get()` returns the field value or null if the field is absent. It joins multiple lines with a comma
     * as RFC 9110 defines. Use {@see all()} for `set-cookie`, whose lines cannot be joined.
     */
    public function get(string $name): ?string
    {
        $lines = $this->lines[strtolower($name)] ?? null;

        if ($lines === null) {
            return null;
        }

        return implode(', ', $lines);
    }

    /**
     * @return list<string> the lines of a field in the order they were added
     */
    public function all(string $name): array
    {
        return $this->lines[strtolower($name)] ?? [];
    }

    /**
     * `with()` replaces the lines of a field. The field keeps its position. An empty list removes the field.
     *
     * @param non-empty-string $name
     * @param string|list<string> $values
     * @throws \ValueError if the name or a value is not valid
     */
    public function with(string $name, string|array $values): self
    {
        $name = self::name($name);
        $lines = $this->lines;
        $values = self::values($name, $values);

        if ($values === []) {
            unset($lines[$name]);
        } else {
            $lines[$name] = $values;
        }

        return clone($this, ['lines' => $lines]);
    }

    /**
     * `withAdded()` adds lines to a field after its existing lines.
     *
     * @param non-empty-string $name
     * @param string|list<string> $values
     * @throws \ValueError if the name or a value is not valid
     */
    public function withAdded(string $name, string|array $values): self
    {
        $name = self::name($name);
        $lines = $this->lines;

        foreach (self::values($name, $values) as $value) {
            $lines[$name][] = $value;
        }

        return clone($this, ['lines' => $lines]);
    }

    /**
     * Adds missing field names to Vary. A wildcard covers every field.
     *
     * @no-named-arguments
     * @throws \ValueError if a name is not a token
     */
    public function withVary(string ...$names): self
    {
        $existing = array_map(trim(...), explode(',', strtolower($this->get('vary') ?? '')));
        $added = [];

        foreach ($names as $name) {
            $key = self::name($name);

            if (!\in_array($key, $existing, strict: true)) {
                $added[$key] ??= $name;
            }
        }

        if ($added === [] || \in_array('*', $existing, strict: true)) {
            return $this;
        }

        if (isset($added['*'])) {
            return $this->with('vary', '*');
        }

        // withAdded expects a list and normalizes values in iteration order.
        // @infection-ignore UnwrapArrayValues
        return $this->withAdded('vary', array_values($added));
    }

    /**
     * Adds each field’s lines after the existing lines for that name.
     *
     * @param HeadersInput $headers
     * @throws \ValueError if a name or a value is not valid
     */
    public function withAddedHeaders(array|self $headers): self
    {
        $lines = $this->lines;

        foreach (self::from($headers)->lines as $name => $values) {
            $lines[$name] = [...($lines[$name] ?? []), ...$values];
        }

        return clone($this, ['lines' => $lines]);
    }

    /**
     * @no-named-arguments
     */
    public function without(string ...$names): self
    {
        $lines = $this->lines;

        foreach ($names as $name) {
            unset($lines[strtolower($name)]);
        }

        return clone($this, ['lines' => $lines]);
    }

    /**
     * @return \Generator<non-empty-lowercase-string, non-empty-list<string>>
     */
    public function getIterator(): \Generator
    {
        foreach ($this->lines as $name => $lines) {
            // @phpstan-ignore cast.useless (PHP turns a numeric name into an int key)
            yield (string) $name => $lines;
        }
    }

    /**
     * @return non-empty-lowercase-string
     * @throws \ValueError
     */
    private static function name(string $name): string
    {
        if (!isToken($name)) {
            throw new \ValueError(\sprintf('A header name must be a token, got %s.', quote($name)));
        }

        return strtolower($name);
    }

    /**
     * @param string|list<string> $values
     * @return list<string>
     * @throws \ValueError
     */
    private static function values(string $name, string|array $values): array
    {
        $trimmed = [];

        foreach ((array) $values as $value) {
            $trimmed[] = self::value($name, $value);
        }

        return $trimmed;
    }

    /**
     * @return array<non-empty-lowercase-string, non-empty-list<string>>
     */
    private static function single(string $name, string $value): array
    {
        /** @var ?string $lastName */
        static $lastName = null;
        /** @var ?string $lastValue */
        static $lastValue = null;
        /** @var array<non-empty-lowercase-string, non-empty-list<string>> $lines */
        static $lines = [];

        if ($name === $lastName && $value === $lastValue) {
            // Rebuilding this single field returns the same lines.
            // @infection-ignore ReturnRemoval, ArrayOneItem
            return $lines;
        }

        $normalized = self::name($name);
        $result = [$normalized => [self::value($normalized, $value)]];

        // The length limit bounds retention. Cache hits and misses produce the same headers.
        if (
            /* @infection-ignore Plus, LessThanOrEqualTo, LessThanOrEqualToNegotiation */
            \strlen($name) + \strlen($value) <= 1024
        ) {
            $lastName = $name;
            $lastValue = $value;
            $lines = $result;
        }

        // A single input field always produces one entry.
        // @infection-ignore ArrayOneItem
        return $result;
    }

    private static function value(string $name, string $value): string
    {
        if (!isFieldValue($value)) {
            throw new \ValueError(\sprintf(
                'A value of the header "%s" must have no control characters, got %s.',
                $name,
                quote($value),
            ));
        }

        return trim($value, " \t");
    }
}
