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
    public bool $isReleased {
        get => $this->release === null;
    }

    /**
     * @var ?\Closure(): void
     */
    private ?\Closure $release;

    /**
     * Use the cleanup operation's deadline to bound a wait.
     *
     * @param callable(): void $release returns the permit under {@see shield()}
     */
    public function __construct(callable $release)
    {
        $this->release = $release(...);
    }

    /**
     * @return bool true on the first release, false on subsequent calls
     */
    public function release(): bool
    {
        $release = $this->release;

        if ($release === null) {
            return false;
        }

        // Before the call: if the release fails, a retry must not return the permit twice.
        $this->release = null;
        shield($release);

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
