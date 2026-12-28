<?php

declare(strict_types=1);

namespace Thesis\Kafka\Consumer\Internal;

/**
 * One partition from assignment or seek until the next seek or rebalance.
 * A pending fetch and its buffered deliveries keep the cursor they started with.
 *
 * @internal
 */
final class Cursor
{
    public bool $isPaused = false;

    public bool $isReplaced = false;

    public bool $isCurrent {
        get => !$this->isReplaced && ($this->session === null || $this->session->isLive);
    }

    /**
     * @param non-negative-int $offset
     */
    public function __construct(
        public int $offset,
        private readonly ?GroupConsumer\GroupSession $session,
    ) {}
}
