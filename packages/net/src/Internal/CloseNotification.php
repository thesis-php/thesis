<?php

declare(strict_types=1);

namespace Thesis\Net\Internal;

/**
 * @internal
 */
final readonly class CloseNotification
{
    /**
     * @param \Closure(): void $notify
     */
    public function __construct(
        private \Closure $notify,
    ) {}

    public function __destruct()
    {
        ($this->notify)();
    }
}
