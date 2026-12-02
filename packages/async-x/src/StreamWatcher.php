<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Io\Poll\Event;
use Thesis\AsyncX\Internal\Loop;
use Thesis\AsyncX\Internal\Suspension;
use Time\Duration;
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
     * @var ?\WeakMap<Suspension, Loop>
     */
    private ?\WeakMap $registrations = null;

    /**
     * The loop owns the notification until delivery or teardown.
     * @var ?\WeakMap<\Closure(): void, array{Loop, \Closure(): void}>
     */
    private ?\WeakMap $readCallbacks = null;

    /**
     * @var ?\WeakMap<Suspension, true>
     */
    private ?\WeakMap $delays = null;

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
        return $this->wait(Event::Read);
    }

    /**
     * Waits for write readiness. Returns false if the watcher closes.
     */
    public function writable(): bool
    {
        return $this->wait(Event::Write);
    }

    /**
     * Waits for peer write shutdown on epoll or readability on other backends.
     */
    public function readHangUp(): bool
    {
        return $this->wait(Event::ReadHangUp);
    }

    /**
     * Runs the callback once, between tasks, when the stream becomes ready.
     * @param callable(): void $callback
     * @throws \LogicException if the watcher is closed or a callback is already pending
     */
    public function onReadable(callable $callback, bool $hangUpOnly = false): void
    {
        if ($this->isClosed || ($this->readCallbacks !== null && \count($this->readCallbacks) > 0)) {
            throw new \LogicException('Register a read callback on an open watcher with no pending callback.');
        }

        $loop = Loop::get();
        $notify = $this->notifyReadable(...);
        $loop->watchStream($this->stream, $hangUpOnly ? Event::ReadHangUp : Event::Read, $notify);
        $this->readCallbacks ??= new \WeakMap();
        $this->readCallbacks[$notify] = [$loop, $callback(...)];
    }

    /**
     * Waits for a retry delay. Closing the watcher ends the wait and returns false.
     */
    public function delay(Duration $duration): bool
    {
        if ($this->isClosed) {
            return false;
        }

        $scope = scope();
        $suspension = new Suspension();
        $cancelTimer = Loop::get()->watchTimer($duration, $suspension);
        $this->delays ??= new \WeakMap();
        $this->delays[$suspension] = true;

        try {
            $scope->waitFor($suspension);
        } finally {
            $cancelTimer();
            unset($this->delays[$suspension]);
        }

        // @phpstan-ignore booleanNot.alwaysTrue (Another fiber can close the watcher during the wait.)
        return !$this->isClosed;
    }

    private function notifyReadable(): void
    {
        foreach ($this->readCallbacks ?? [] as $notify => [, $callback]) {
            unset($this->readCallbacks[$notify]);
            $callback();

            return;
        }
    }

    /**
     * @param Event::Read|Event::ReadHangUp|Event::Write $event
     */
    private function wait(Event $event): bool
    {
        if ($this->isClosed) {
            return false;
        }

        $scope = scope();

        $suspension = new Suspension();
        $loop = Loop::get();

        $loop->watchStream($this->stream, $event, $suspension);
        $this->registrations ??= new \WeakMap();
        $this->registrations[$suspension] = $loop;

        try {
            $scope->waitFor($suspension);
        } catch (\Throwable $error) {
            if (!$this->isClosed) {
                $loop->unwatchStream($this->stream, $suspension);
            }

            throw $error;
        } finally {
            unset($this->registrations[$suspension]);
        }

        // @phpstan-ignore booleanNot.alwaysTrue (Another fiber can close the watcher during the wait.)
        return !$this->isClosed;
    }

    public function close(): void
    {
        $this->isClosed = true;
        foreach ($this->delays ?? [] as $delay => $_) {
            $delay->wake();
        }
        $this->delays = null;

        foreach ($this->registrations ?? [] as $waiter => $loop) {
            $loop->unwatchStream($this->stream, $waiter);
            $waiter->wake();
        }

        $this->registrations = null;

        // Releasing the callback can run a user destructor. Finish waking the waiters first.
        foreach ($this->readCallbacks ?? [] as $notify => [$loop]) {
            $loop->unwatchStream($this->stream, $notify);
        }
        $this->readCallbacks = null;
    }

    private function __clone() {}
}
