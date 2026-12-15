<?php

declare(strict_types=1);

namespace Thesis\Async;

use Io\Poll\Event;
use Thesis\Async\Internal\Suspension;
use Time\Duration;
use function Thesis\Async\Internal\scope;
use const Thesis\Async\Internal\LOOP;

/**
 * Owns the readiness waits on a non-blocking stream. Call close() before closing the stream.
 *
 * @api
 */
final class StreamWatcher
{
    public private(set) bool $isClosed = false;

    /**
     * @var ?\WeakReference<Suspension>
     */
    private ?\WeakReference $first = null;

    private ?string $firstId = null;

    /**
     * @var ?\WeakMap<Suspension, string>
     */
    private ?\WeakMap $registrations = null;

    /**
     * @var (\Closure(): void)|null
     */
    private ?\Closure $readCallback = null;

    private ?string $readCallbackId = null;

    /**
     * @var ?\WeakMap<Suspension, true>
     */
    private ?\WeakMap $delays = null;

    /**
     * @param resource $stream
     * @param bool $unbuffered true if reads never leave bytes in the PHP stream buffer
     */
    public function __construct(
        private readonly mixed $stream,
        private readonly bool $unbuffered = false,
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
     * Pass probe: true to check buffered input in the next batch without waiting for a kernel event.
     * If the probe finds no input, register again without the flag to wait for readiness.
     *
     * @param callable(): void $callback
     * @throws \LogicException if the watcher is closed or a callback is already pending
     */
    public function onReadable(callable $callback, bool $hangUpOnly = false, bool $probe = false): void
    {
        if ($this->isClosed || $this->readCallback !== null) {
            throw new \LogicException('Register a read callback on an open watcher with no pending callback.');
        }

        $notify = $this->notifyReadable(...);

        if ($probe) {
            LOOP->queue($notify);
        } else {
            $event = $hangUpOnly ? Event::ReadHangUp : Event::Read;
            $this->readCallbackId = LOOP->watchStream($this->stream, $event, $notify, $this->unbuffered);
        }

        $this->readCallback = $callback(...);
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
        $timerId = LOOP->scheduleAfter($duration, $suspension);
        $this->delays ??= new \WeakMap();
        // The weak keys are the waiting suspensions. close() ignores their values.
        // @infection-ignore TrueValue
        $this->delays[$suspension] = true;

        try {
            $scope->waitFor($suspension);
        } finally {
            LOOP->cancel($timerId);
            unset($this->delays[$suspension]);
        }

        // @phpstan-ignore booleanNot.alwaysTrue (Another fiber can close the watcher during the wait.)
        return !$this->isClosed;
    }

    private function notifyReadable(): void
    {
        $callback = $this->readCallback;
        $this->readCallback = null;
        $this->readCallbackId = null;

        if ($callback !== null) {
            $callback();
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

        $id = LOOP->watchStream($this->stream, $event, $suspension, $this->unbuffered);
        // Once waits overlap, keep their insertion order for close().
        $first = $this->first === null && $this->registrations === null;

        if ($first) {
            $this->first = \WeakReference::create($suspension);
            $this->firstId = $id;
        } else {
            $this->registrations ??= new \WeakMap();
            $this->registrations[$suspension] = $id;
        }

        try {
            $scope->waitFor($suspension);
        } catch (\Throwable $error) {
            LOOP->cancel($id);

            throw $error;
        } finally {
            if ($first) {
                $this->first = null;
                $this->firstId = null;
            } else {
                unset($this->registrations[$suspension]);
            }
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

        if ($this->firstId !== null) {
            \assert($this->first !== null);
            $first = $this->first->get();
            \assert($first !== null);
            LOOP->cancel($this->firstId);
            $first->wake();
            $this->first = null;
            $this->firstId = null;
        }

        foreach ($this->registrations ?? [] as $waiter => $id) {
            LOOP->cancel($id);
            $waiter->wake();
        }

        $this->registrations = null;

        // Releasing the callback can run a user destructor. Finish waking the waiters first.
        if ($this->readCallbackId !== null) {
            LOOP->cancel($this->readCallbackId);
            $this->readCallbackId = null;
        }
        $this->readCallback = null;
    }

    private function __clone() {}
}
