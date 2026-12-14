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

    // Only the permanent Loop may own permanent storage. Temporary pollers remain collectible.
    private array $streams {
        &get {
            if ($this->singleton) {
                return self::$persistent;
            }

            return $this->local;
        }
    }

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
        get => $this->streams === [];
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

        if (isset($this->streams[$streamId])) {
            $this->streams[$streamId]->add($id, $event, $waiter, $edgeTriggered);
        } else {
            $this->streams[$streamId] = new WatchedStream($this->poll, $stream, $event, $id, $waiter, $edgeTriggered);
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
        \assert(isset($this->streams[$streamId]));
        $registration = $this->streams[$streamId];

        if (!$registration->remove($id)) {
            // Other waiters still need every watched direction. An update would keep them all.
            // @infection-ignore ReturnRemoval
            return true;
        }

        if (!isset($this->pendingUpdates[$streamId]) && !$registration->update()) {
            unset($this->streams[$streamId]);
        }

        return true;
    }

    public function wakeReady(int $streamId): void
    {
        \assert(isset($this->streams[$streamId]));

        $registration = $this->streams[$streamId];
        $registration->wakeReady($this->registrations);
        $this->pendingUpdates[$streamId] = $registration;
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
                unset($this->streams[$streamId]);
            }
        }

        $this->pendingUpdates = [];
    }
}
