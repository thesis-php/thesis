<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Io\Poll\Backend;
use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\Watcher;
use Thesis\AsyncX\Internal\Loop;
use Thesis\AsyncX\Internal\Suspension;

/**
 * @internal
 */
final class StreamWatchers
{
    /**
     * @var array<int, WatchedStream>
     */
    private array $streams = [];

    /**
     * @var array<int, WatchedStream>
     */
    private array $pendingUpdates = [];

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
    public function add(mixed $stream, Event $event, Suspension|\Closure $waiter): void
    {
        if ($event === Event::ReadHangUp && $this->poll->getBackend() !== Backend::Epoll) {
            $event = Event::Read;
        }

        $id = get_resource_id($stream);
        $registration = $this->streams[$id] ??= new WatchedStream($this->poll, $stream, $event);
        $registration->add($event, $waiter);
    }

    /**
     * @param resource $stream
     * @param Suspension|(\Closure(): void) $waiter
     */
    public function remove(mixed $stream, Suspension|\Closure $waiter): void
    {
        $id = get_resource_id($stream);

        $registration = $this->streams[$id] ?? null;

        if ($registration === null || !$registration->remove($waiter)) {
            return;
        }

        if (!isset($this->pendingUpdates[$id]) && !$registration->update()) {
            unset($this->streams[$id]);
        }
    }

    public function wakeReady(Watcher $watcher, Loop $loop): void
    {
        $id = $watcher->getData();
        \assert(\is_int($id) && isset($this->streams[$id]));

        $registration = $this->streams[$id];
        $registration->wakeReady($loop);
        $this->pendingUpdates[$id] = $registration;
    }

    public function flush(): void
    {
        if ($this->pendingUpdates === []) {
            return;
        }

        foreach ($this->pendingUpdates as $id => $stream) {
            if (!$stream->update()) {
                unset($this->streams[$id]);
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
        $this->streams = [];
    }
}
