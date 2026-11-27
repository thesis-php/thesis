<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Io\Poll\Watcher;

/**
 * @internal
 */
final class StreamSubscription implements Cancel
{
    /**
     * @internal
     */
    public function __construct(
        private ?Watcher $watcher,
        private int &$streamCount,
    ) {}

    public function cancel(): void
    {
        if ($this->watcher !== null) {
            $this->watcher->remove();
            $this->watcher = null;
            --$this->streamCount;
        }
    }
}
