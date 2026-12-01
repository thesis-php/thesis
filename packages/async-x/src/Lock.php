<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

/**
 * A held permit that any fiber can release.
 *
 * @api
 */
final class Lock
{
    public private(set) bool $isReleased = false;

    /**
     * @var callable(): void
     */
    private readonly mixed $release;

    /**
     * Use the cleanup operation's deadline to bound a wait.
     *
     * @param callable(): void $release returns the permit under {@see shield()}
     */
    public function __construct(callable $release)
    {
        $this->release = $release;
    }

    /**
     * @return bool true on the first release, false on subsequent calls
     */
    public function release(): bool
    {
        if ($this->isReleased) {
            return false;
        }

        // Before the call: if the release fails, a retry must not return the permit twice.
        $this->isReleased = true;
        shield($this->release);

        return true;
    }

    /**
     * Releases a remaining permit. Release explicitly if the callback can suspend during fiber destruction.
     */
    public function __destruct()
    {
        $this->release();
    }

    private function __clone() {}
}
