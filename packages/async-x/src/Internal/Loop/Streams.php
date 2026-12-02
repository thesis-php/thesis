<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Io\Poll\Backend;
use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\Watcher;
use Thesis\AsyncX\Internal\Loop;
use Thesis\AsyncX\Internal\Suspension;
use function Thesis\AsyncX\Internal\nextWatcherId;

/**
 * @internal
 */
final class Streams
{
    /**
     * @var array<int, WatchedStream>
     */
    private array $streams = [];

    /**
     * @var array<int, WatchedStream>
     */
    private array $pendingUpdates = [];

    /**
     * @var array<string, int> stream resource ID by registration ID
     */
    private array $registrations = [];

    public bool $isEmpty {
        get => $this->streams === [];
    }

    public function __construct(
        private readonly Context $poll,
    ) {}

    /**
     * @param resource $stream
     * @param Event::Read|Event::ReadHangUp|Event::Write $event
     * @param Suspension|(\Closure(): void) $waiter
     */
    public function add(mixed $stream, Event $event, Suspension|\Closure $waiter): string
    {
        if ($event === Event::ReadHangUp && $this->poll->getBackend() !== Backend::Epoll) {
            $event = Event::Read;
        }

        $streamId = get_resource_id($stream);
        $registration = $this->streams[$streamId] ??= new WatchedStream($this->poll, $stream, $event);
        $id = nextWatcherId();
        $registration->add($id, $event, $waiter);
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
            return true;
        }

        if (!isset($this->pendingUpdates[$streamId]) && !$registration->update()) {
            unset($this->streams[$streamId]);
        }

        return true;
    }

    public function wakeReady(Watcher $watcher, Loop $loop): void
    {
        $streamId = $watcher->getData();
        \assert(\is_int($streamId) && isset($this->streams[$streamId]));

        $registration = $this->streams[$streamId];
        $registration->wakeReady($loop, $this->registrations);
        $this->pendingUpdates[$streamId] = $registration;
    }

    public function flush(): void
    {
        if ($this->pendingUpdates === []) {
            return;
        }

        foreach ($this->pendingUpdates as $streamId => $stream) {
            if (!$stream->update()) {
                unset($this->streams[$streamId]);
            }
        }

        $this->pendingUpdates = [];
    }

    public function clear(): void
    {
        foreach ($this->streams as $registration) {
            if ($registration->watcher->isActive()) {
                $registration->watcher->remove();
            }
        }

        $this->pendingUpdates = [];
        $this->registrations = [];
        $this->streams = [];
    }
}
