<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\Watcher;
use Thesis\AsyncX\Internal\Suspension;

/**
 * One stream's registration in a poll context.
 *
 * @internal
 */
final class WatchedStream
{
    public readonly Watcher $watcher;

    /**
     * @var array<int, Suspension>
     */
    private array $readers = [];

    /**
     * @var array<int, Suspension>
     */
    private array $writers = [];

    /**
     * @param resource $stream
     */
    public function __construct(Context $poll, mixed $stream, Event $event)
    {
        $this->watcher = $poll->add(
            handle: new \StreamPollHandle($stream),
            events: [$event],
            data: get_resource_id($stream),
        );
    }

    public function addReader(Suspension $suspension): void
    {
        if ($this->watcher->getWatchedEvents() === [Event::Write]) {
            $this->watcher->modifyEvents([Event::Read, Event::Write]);
        }

        $this->readers[$suspension->id] = $suspension;
    }

    public function addWriter(Suspension $suspension): void
    {
        if ($this->watcher->getWatchedEvents() === [Event::Read]) {
            $this->watcher->modifyEvents([Event::Read, Event::Write]);
        }

        $this->writers[$suspension->id] = $suspension;
    }

    /**
     * Returns true when a direction loses its last waiter.
     */
    public function remove(Suspension $suspension): bool
    {
        if (isset($this->readers[$suspension->id])) {
            unset($this->readers[$suspension->id]);

            return $this->readers === [];
        }

        if (isset($this->writers[$suspension->id])) {
            unset($this->writers[$suspension->id]);

            return $this->writers === [];
        }

        return false;
    }

    /**
     * Applies pending removals before polling. Returns false if the registration is now empty.
     */
    public function update(): bool
    {
        if ($this->readers === [] && $this->writers === []) {
            if ($this->watcher->isActive()) {
                $this->watcher->remove();
            }

            return false;
        }

        if ($this->readers === [] || $this->writers === []) {
            $events = $this->readers === [] ? [Event::Write] : [Event::Read];

            if ($this->watcher->getWatchedEvents() !== $events) {
                $this->watcher->modifyEvents($events);
            }
        }

        return true;
    }

    public function wakeReady(): void
    {
        $failed = $this->watcher->hasTriggered(Event::Error) || $this->watcher->hasTriggered(Event::HangUp);

        if ($failed || $this->watcher->hasTriggered(Event::Read)) {
            foreach ($this->readers as $suspension) {
                $suspension->wake();
            }
            $this->readers = [];
        }

        if ($failed || $this->watcher->hasTriggered(Event::Write)) {
            foreach ($this->writers as $suspension) {
                $suspension->wake();
            }
            $this->writers = [];
        }
    }
}
