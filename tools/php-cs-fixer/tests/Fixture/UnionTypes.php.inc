<?php

declare(strict_types=1);

namespace Example;

/**
 * @phpstan-type Context array<array-key, scalar|null|NormalizedException>
 */
final class UnionTypes
{
    public const string|null LABEL = null;

    /**
     * @var Deferred<Task<void>|null>|null
     */
    private Deferred|null $task = null;

    /**
     * @var array{callback: null|callable(): int, result: callable(): (int|null), both: (Alpha&Zed)|null}
     */
    private array $handlers;

    /**
     * @param (callable(Record|string): ?Duration)|Duration|null $ttl a value like X|Y|null
     * @param non-empty-list<string>|class-string|positive-int|null $key
     * @return list<array{result: \Zed|\Alpha|float|false|int|null, message: non-empty-string|null}>
     */
    public function load(callable | Duration | null $ttl, array|string|int|null $key): array
    {
        /** @var (\Closure(): void)|null */
        $callback = callback();

        return records(READ | WRITE);
    }

    public function read((Zed&Alpha)|string|null $input): \Closure|\Zed|array|bool|Alpha|float|int
    {
        return false;
    }

    /**
     * @return Record|'a|b'|0|false
     */
    public function result(): Record|string|int|false
    {
        return 'a|b';
    }
}
-----
<?php

declare(strict_types=1);

namespace Example;

/**
 * @phpstan-type Context array<array-key, null|scalar|NormalizedException>
 */
final class UnionTypes
{
    public const ?string LABEL = null;

    /**
     * @var ?Deferred<?Task<void>>
     */
    private ?Deferred $task = null;

    /**
     * @var array{callback: ?callable(): int, result: callable(): (?int), both: null|(Alpha&Zed)}
     */
    private array $handlers;

    /**
     * @param null|Duration|(callable(string|Record): ?Duration) $ttl a value like X|Y|null
     * @param null|positive-int|class-string|non-empty-list<string> $key
     * @return list<array{result: null|false|int|float|\Zed|\Alpha, message: ?non-empty-string}>
     */
    public function load(null|Duration|callable $ttl, null|int|string|array $key): array
    {
        /** @var ?\Closure(): void */
        $callback = callback();

        return records(READ | WRITE);
    }

    public function read(null|string|(Zed&Alpha) $input): bool|int|float|array|\Zed|Alpha|\Closure
    {
        return false;
    }

    /**
     * @return false|0|'a|b'|Record
     */
    public function result(): false|int|string|Record
    {
        return 'a|b';
    }
}
