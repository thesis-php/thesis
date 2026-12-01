<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Thesis\AsyncX\Internal\Loop;
use Thesis\AsyncX\Internal\Suspension;
use function Thesis\AsyncX\Internal\scope;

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
    private array $registrations = [];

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

        $scope = scope();

        $suspension = new Suspension();
        $loop = Loop::get();

        if ($writable) {
            $loop->watchWritable($this->stream, $suspension);
        } else {
            $loop->watchReadable($this->stream, $suspension);
        }

        $this->registrations[$suspension->id] = [$suspension, $loop];

        try {
            $scope->waitFor($suspension);
        } catch (\Throwable $error) {
            if (!$this->isClosed) {
                $loop->unwatchStream($this->stream, $suspension);
            }

            throw $error;
        } finally {
            unset($this->registrations[$suspension->id]);
        }

        // @phpstan-ignore booleanNot.alwaysTrue (Another fiber can close the watcher during the wait.)
        return !$this->isClosed;
    }

    public function close(): void
    {
        $this->isClosed = true;

        foreach ($this->registrations as [$suspension, $loop]) {
            $loop->unwatchStream($this->stream, $suspension);
            $suspension->wake();
        }

        $this->registrations = [];
    }

    private function __clone() {}
}
