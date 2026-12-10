<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

/**
 * @internal
 */
final class BodyReadLimits
{
    /**
     * @var ?non-negative-int
     */
    public private(set) ?int $maxBytes = null;

    /**
     * @var ?positive-int
     */
    public private(set) ?int $minBytesPerSecond = null;

    private bool $taken = false;

    public function limitBodySize(int $maxBytes): void
    {
        $this->assertBodyAvailable();

        if ($maxBytes < 0) {
            throw new \ValueError('Maximum body size must be non-negative.');
        }

        $this->maxBytes = min($this->maxBytes ?? $maxBytes, $maxBytes);
    }

    public function requireBodyRate(int $minBytesPerSecond): void
    {
        $this->assertBodyAvailable();

        if ($minBytesPerSecond <= 0) {
            throw new \ValueError('Minimum body rate must be positive.');
        }

        $this->minBytesPerSecond = max($this->minBytesPerSecond ?? $minBytesPerSecond, $minBytesPerSecond);
    }

    public function freeze(): void
    {
        $this->taken = true;
    }

    private function assertBodyAvailable(): void
    {
        if ($this->taken) {
            throw new \LogicException('The request body has already been taken.');
        }
    }
}
