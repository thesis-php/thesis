<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

/**
 * @internal
 */
final class PermitPools
{
    /**
     * @var array<array-key, PermitPool> keys in use
     */
    private array $pools = [];

    /**
     * @param positive-int $permits per key
     */
    public function __construct(
        private readonly int $permits,
    ) {}

    public function forKey(int|string $key): PermitPool
    {
        return $this->pools[$key] ??= new PermitPool($this->permits, $this, $key);
    }

    public function isLocked(int|string $key): bool
    {
        return $this->pools[$key]->isLocked ?? false;
    }

    public function forget(int|string $key): void
    {
        unset($this->pools[$key]);
    }
}
