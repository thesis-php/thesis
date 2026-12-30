<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer\Internal;

use Time\Duration;
use function Thesis\Async\onTimer;

/**
 * The first open batch starts the producer's linger interval. Batches opened before it ends
 * share the deadline so their partition workers can send them together.
 *
 * @internal
 */
final class Linger
{
    /**
     * @var \WeakMap<OpenBatch, \Closure(OpenBatch): void>
     */
    private \WeakMap $pending;

    /**
     * @var ?\Closure(): void
     */
    private ?\Closure $cancel = null;

    public function __construct(
        private readonly Duration $duration,
    ) {
        $this->pending = new \WeakMap();
    }

    /**
     * @param \Closure(OpenBatch): void $release
     */
    public function add(OpenBatch $batch, \Closure $release): void
    {
        $this->pending[$batch] = $release;
        $this->cancel ??= onTimer($this->duration, $this->expire(...));
    }

    public function remove(OpenBatch $batch): void
    {
        unset($this->pending[$batch]);

        if ($this->cancel !== null && \count($this->pending) === 0) {
            ($this->cancel)();
            $this->cancel = null;
        }
    }

    private function expire(): void
    {
        $pending = $this->pending;
        $this->pending = new \WeakMap();
        $this->cancel = null;

        foreach ($pending as $batch => $release) {
            $release($batch);
        }
    }
}
