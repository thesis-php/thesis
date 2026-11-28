<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Io\Poll\Watcher;
use Thesis\AsyncX\Internal\Cancel;

/**
 * @internal
 */
final class StreamSubscription implements Cancel
{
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
