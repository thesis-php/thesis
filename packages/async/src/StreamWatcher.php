<?php

declare(strict_types=1);

namespace Thesis\Async;

use Io\Poll\Event;
use Thesis\Async\Internal\PendingCallback;
use Thesis\Async\Internal\Suspension;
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

    private ?PendingCallback $observer = null;

    private ?string $firstId = null;

    /**
     * @var array<string, true> overlapping waits in registration order
     */
    private array $registrations = [];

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
     *
     * @throws Cancelled if the calling task was cancelled while waiting
     */
    public function awaitReadable(): bool
    {
        return $this->wait(Event::Read);
    }

    /**
     * Waits for write readiness. Returns false if the watcher closes.
     *
     * @throws Cancelled if the calling task was cancelled while waiting
     */
    public function awaitWritable(): bool
    {
        return $this->wait(Event::Write);
    }

    /**
     * Waits for peer write shutdown on epoll or readability on other backends.
     * Returns false if the watcher closes.
     *
     * @throws Cancelled if the calling task was cancelled while waiting
     */
    public function awaitReadHangUp(): bool
    {
        return $this->wait(Event::ReadHangUp);
    }

    /**
     * Runs once between tasks on read readiness, including EOF.
     * Closing the watcher also cancels pending delivery.
     *
     * @param callable(): void $callback must not suspend
     * @return \Closure(): void cancels the notification, even if queued
     * @throws \LogicException if the watcher is closed or a read callback is already pending
     */
    public function onReadable(callable $callback): \Closure
    {
        return $this->subscribe(Event::Read, $callback(...));
    }

    /**
     * Runs once between tasks on peer write shutdown on epoll or readability on other backends.
     * Closing the watcher also cancels pending delivery.
     *
     * @param callable(): void $callback must not suspend
     * @return \Closure(): void cancels the notification, even if queued
     * @throws \LogicException if the watcher is closed or a read callback is already pending
     */
    public function onReadHangUp(callable $callback): \Closure
    {
        return $this->subscribe(Event::ReadHangUp, $callback(...));
    }

    /**
     * @param Event::Read|Event::ReadHangUp $event
     * @param \Closure(): void $callback
     * @return \Closure(): void
     */
    private function subscribe(Event $event, \Closure $callback): \Closure
    {
        if ($this->isClosed || $this->observer?->isPending === true) {
            throw new \LogicException('Register a read callback on an open watcher with no pending callback.');
        }

        $this->observer = PendingCallback::watchStream($this->stream, $event, $callback, $this->unbuffered);

        return $this->observer->cancel(...);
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

        // Keep a lone wait out of the table. Reusing the first slot too soon would reorder wakes on close.
        $first = $this->firstId === null && $this->registrations === [];

        if ($first) {
            $this->firstId = $id;
        } else {
            // Only the keys identify registrations.
            // @infection-ignore TrueValue
            $this->registrations[$id] = true;
        }

        try {
            $scope->waitFor($suspension);
        } catch (\Throwable $error) {
            LOOP->cancel($id);

            throw $error;
        } finally {
            if ($first) {
                $this->firstId = null;
            } else {
                unset($this->registrations[$id]);
            }
        }

        // @phpstan-ignore booleanNot.alwaysTrue (Another fiber can close the watcher during the wait.)
        return !$this->isClosed;
    }

    public function close(): void
    {
        $this->isClosed = true;

        if ($this->firstId !== null) {
            LOOP->interruptStream($this->firstId);
            $this->firstId = null;
        }

        foreach ($this->registrations as $id => $_) {
            LOOP->interruptStream($id);
        }

        $this->registrations = [];

        // Wake all waits before releasing a callback whose captured objects may throw on destruction.
        $this->observer?->cancel();
    }

    private function __clone() {}
}
