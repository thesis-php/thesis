<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Thesis\AsyncX\Internal\Loop;
use Thesis\AsyncX\Internal\Suspension;

/**
 * Owns the readiness waits on a non-blocking stream. Call close() before closing the stream.
 *
 * @api
 */
final class StreamWatcher
{
    public private(set) bool $isClosed = false;

    /**
     * @var array<int, array{Suspension, Loop}>
     */
    private array $waits = [];

    /**
     * @param resource $stream
     */
    public function __construct(
        private readonly mixed $stream,
    ) {}

    /**
     * Waits for read readiness, including EOF. Returns false if the watcher closes.
     */
    public function readable(): bool
    {
        return $this->wait(writable: false);
    }

    /**
     * Waits for write readiness. Returns false if the watcher closes.
     */
    public function writable(): bool
    {
        return $this->wait(writable: true);
    }

    private function wait(bool $writable): bool
    {
        if ($this->isClosed) {
            return false;
        }

        $wait = Suspension::cancellable();
        $loop = Loop::get();

        if ($writable) {
            $loop->watchWritable($this->stream, $wait);
        } else {
            $loop->watchReadable($this->stream, $wait);
        }

        $id = spl_object_id($wait);
        $this->waits[$id] = [$wait, $loop];

        try {
            $wait->suspend();
        } finally {
            // @phpstan-ignore booleanNot.alwaysTrue (close() can remove the wait while it is suspended.)
            if (!$this->isClosed) {
                unset($this->waits[$id]);
                $loop->unwatchStream($this->stream, $wait);
            }
        }

        // @phpstan-ignore booleanNot.alwaysTrue (Another fiber can close the watcher during the wait.)
        return !$this->isClosed;
    }


    public function close(): void
    {
        $this->isClosed = true;

        foreach ($this->waits as [$wait, $loop]) {
            $loop->unwatchStream($this->stream, $wait);
            $wait->wake();
        }

        $this->waits = [];
    }

    private function __clone() {}
}
