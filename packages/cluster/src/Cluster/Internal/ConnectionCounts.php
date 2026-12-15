<?php

declare(strict_types=1);

namespace Thesis\Cluster\Internal;

use Thesis\Cluster\ClusterException;
use Thesis\Io\Buffer;
use Thesis\Io\Stream;
use Thesis\Io\UnexpectedEof;

/**
 * @internal
 */
final class ConnectionCounts
{
    /**
     * @var non-empty-list<int>
     */
    private array $open;

    private int $next = 0;

    /**
     * @param positive-int $workers
     */
    public function __construct(int $workers)
    {
        $this->open = array_fill(0, $workers, 0);
    }

    /**
     * Reserve the connection before the handoff can suspend. A failed handoff stops the dispatcher.
     */
    public function assign(): int
    {
        $minimum = min($this->open);

        do {
            $index = $this->next;
            \assert(isset($this->open[$index]));
            $this->next = ($index + 1) % \count($this->open);
        } while ($this->open[$index] !== $minimum);

        ++$this->open[$index];

        return $index;
    }

    public function receive(int $index, Stream $control): void
    {
        \assert(isset($this->open[$index]));
        $buffer = new Buffer();

        while (true) {
            try {
                $buffer->fill($control, 4);
            } catch (UnexpectedEof) {
                // The process watcher reports an unexpected exit with the worker's status.
                return;
            }

            $closed = $buffer->readUint32();

            if ($closed > $this->open[$index]) {
                throw new ClusterException("Worker {$index} reported more closes than connections.");
            }

            $this->open[$index] -= $closed;
        }
    }

    private function __clone() {}
}
