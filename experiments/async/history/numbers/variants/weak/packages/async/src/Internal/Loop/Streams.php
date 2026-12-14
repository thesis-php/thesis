<?php

declare(strict_types=1);

namespace Thesis\Async\Internal\Loop;

use Io\Poll\Backend;
use Io\Poll\Context;
use Io\Poll\Event;
use Thesis\Async\Internal\Suspension;
use function Thesis\Async\Internal\nextWatcherId;

/**
 * @internal
 */
final class Streams
{
    /**
     * @var array<int, WatchedStream>
     */
    private static array $persistent = [];

    private array $local = [];

    /**
     * @var array<int, WatchedStream>
     */
    private array $pendingUpdates = [];

    /**
     * @var array<string, int> stream resource ID by registration ID
     */
    private array $registrations = [];

    private readonly bool $epoll;

    public bool $isEmpty {
        get => $this->singleton ? self::$persistent === [] : $this->local === [];
    }

    public function __construct(
        private readonly Context $poll,
        private readonly bool $singleton = false,
    ) {
        $this->epoll = $poll->getBackend() === Backend::Epoll;
    }

    /**
     * @param resource $stream
     * @param Event::Read|Event::ReadHangUp|Event::Write $event
     * @param Suspension|(\Closure(): void) $waiter
     */
    public function add(mixed $stream, Event $event, Suspension|\Closure $waiter, bool $unbuffered = false): string
    {
        if ($event === Event::ReadHangUp && !$this->epoll) {
            $event = Event::Read;
        }

        $streamId = get_resource_id($stream);
        $id = nextWatcherId();
        $edgeTriggered = $this->epoll && $unbuffered;

        $existing = $this->singleton ? (self::$persistent[$streamId] ?? null) : ($this->local[$streamId] ?? null);
        if ($existing !== null) {
            $existing->add($id, $event, $waiter, $edgeTriggered);
        } elseif ($this->singleton) {
            self::$persistent[$streamId] = new WatchedStream($this->poll, $stream, $event, $id, $waiter, $edgeTriggered);
        } else {
            $this->local[$streamId] = new WatchedStream($this->poll, $stream, $event, $id, $waiter, $edgeTriggered);
        }

        $this->registrations[$id] = $streamId;

        return $id;
    }

    public function cancel(string $id): bool
    {
        if (!isset($this->registrations[$id])) {
            return false;
        }

        $streamId = $this->registrations[$id];
        unset($this->registrations[$id]);
        \assert($this->singleton ? isset(self::$persistent[$streamId]) : isset($this->local[$streamId]));
        $registration = $this->singleton ? self::$persistent[$streamId] : $this->local[$streamId];

        if (!$registration->remove($id)) {
            // Other waiters still need every watched direction. An update would keep them all.
            // @infection-ignore ReturnRemoval
            return true;
        }

        if (!isset($this->pendingUpdates[$streamId]) && !$registration->update()) {
            $this->forget($streamId);
        }

        return true;
    }

    public function wakeReady(int $streamId): void
    {
        \assert($this->singleton ? isset(self::$persistent[$streamId]) : isset($this->local[$streamId]));

        $registration = $this->singleton ? self::$persistent[$streamId] : $this->local[$streamId];
        $registration->wakeReady($this->registrations);
        $this->pendingUpdates[$streamId] = $registration;
    }

    private function forget(int $streamId): void
    {
        if ($this->singleton) {
            unset(self::$persistent[$streamId]);
        } else {
            unset($this->local[$streamId]);
        }
    }

    public function flush(): void
    {
        if ($this->pendingUpdates === []) {
            // Avoid walking and resetting an empty table on each tick.
            // @infection-ignore ReturnRemoval
            return;
        }

        foreach ($this->pendingUpdates as $streamId => $stream) {
            if (!$stream->update()) {
                $this->forget($streamId);
            }
        }

        $this->pendingUpdates = [];
    }
}
