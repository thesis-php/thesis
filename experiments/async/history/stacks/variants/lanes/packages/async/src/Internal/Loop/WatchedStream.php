<?php

declare(strict_types=1);

namespace Thesis\Async\Internal\Loop;

use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\Watcher;
use Thesis\Async\Internal\Suspension;
use const Thesis\Async\Internal\LOOP;

/**
 * One stream's registration in a poll context.
 *
 * @internal
 */
final class WatchedStream
{
    private readonly Watcher $watcher;

    /** @var array<string, Suspension|(\Closure(): void)> */
    private array $readers = [];

    /** @var array<string, Suspension|(\Closure(): void)> */
    private array $writers = [];

    /** @var array<string, Suspension|(\Closure(): void)> */
    private array $hangups = [];

    /**
     * @param resource $stream
     * @param Suspension|(\Closure(): void) $waiter
     */
    public function __construct(
        Context $poll,
        mixed $stream,
        Event $event,
        string $id,
        Suspension|\Closure $waiter,
        private bool $edgeTriggered,
    ) {
        $this->watcher = $poll->add(
            handle: new \StreamPollHandle($stream),
            events: $edgeTriggered ? [$event, Event::EdgeTriggered] : [$event],
            data: get_resource_id($stream),
        );
        $this->register($event, $id, $waiter);
    }

    /**
     * @param Suspension|(\Closure(): void) $waiter
     */
    public function add(string $id, Event $event, Suspension|\Closure $waiter, bool $edgeTriggered): void
    {
        if ($this->edgeTriggered && !$edgeTriggered) {
            // A second owner may need bytes already in PHP's read buffer.
            $this->watcher->modifyEvents($this->directions($event));
            $this->edgeTriggered = false;
        } elseif ($this->hasWaiters() && !$this->watches($event)) {
            // After the last wait wakes, flush() applies the next wait's directions before polling.
            $events = $this->watcher->getWatchedEvents();

            if (!\in_array($event, $events, strict: true)) {
                $this->watcher->modifyEvents([...$events, $event]);
            }
        }

        $this->register($event, $id, $waiter);
    }

    private function register(Event $event, string $id, Suspension|\Closure $waiter): void
    {
        match ($event) {
            Event::Read => $this->readers[$id] = $waiter,
            Event::Write => $this->writers[$id] = $waiter,
            Event::ReadHangUp => $this->hangups[$id] = $waiter,
        };
    }

    private function hasWaiters(): bool
    {
        return $this->readers !== [] || $this->writers !== [] || $this->hangups !== [];
    }

    private function watches(Event $event): bool
    {
        return match ($event) {
            Event::Read => $this->readers !== [],
            Event::Write => $this->writers !== [],
            Event::ReadHangUp => $this->hangups !== [],
        };
    }

    public function remove(string $id): bool
    {
        if (isset($this->readers[$id])) {
            unset($this->readers[$id]);

            return $this->readers === [];
        }
        if (isset($this->writers[$id])) {
            unset($this->writers[$id]);

            return $this->writers === [];
        }
        if (isset($this->hangups[$id])) {
            unset($this->hangups[$id]);

            return $this->hangups === [];
        }

        return false;
    }

    public function update(): bool
    {
        if (!$this->hasWaiters()) {
            if ($this->watcher->isActive()) {
                $this->watcher->remove();
            }

            return false;
        }

        $needed = $this->directions();

        if ($this->edgeTriggered) {
            // EPOLL_CTL_MOD checks readiness again even if a new wait needs exactly the same events.
            $this->watcher->modifyEvents([...$needed, Event::EdgeTriggered]);
        } elseif ($needed !== $this->watcher->getWatchedEvents()) {
            $this->watcher->modifyEvents($needed);
        }

        return true;
    }

    /**
     * @param array<string, int> $registrations
     */
    public function wakeReady(array &$registrations): void
    {
        $all = ($this->writers === [] && $this->hangups === [])
            || ($this->readers === [] && ($this->hangups === [] || $this->writers === []))
            || $this->watcher->hasTriggered(Event::Error)
            || $this->watcher->hasTriggered(Event::HangUp);

        if ($this->readers !== [] && ($all || $this->watcher->hasTriggered(Event::Read))) {
            $this->wake($this->readers, $registrations);
            $this->readers = [];
        }
        if ($this->writers !== [] && ($all || $this->watcher->hasTriggered(Event::Write))) {
            $this->wake($this->writers, $registrations);
            $this->writers = [];
        }
        if ($this->hangups !== [] && ($all || $this->watcher->hasTriggered(Event::ReadHangUp))) {
            $this->wake($this->hangups, $registrations);
            $this->hangups = [];
        }
    }

    /**
     * @param array<string, Suspension|(\Closure(): void)> $waiters
     * @param array<string, int> $registrations
     */
    private function wake(array $waiters, array &$registrations): void
    {
        foreach ($waiters as $id => $waiter) {
            unset($registrations[$id]);

            if ($waiter instanceof Suspension) {
                $waiter->wake();
            } else {
                LOOP->queue($waiter);
            }
        }
    }

    /**
     * @return list<Event>
     */
    private function directions(?Event $added = null): array
    {
        $events = [];

        foreach ([Event::Read, Event::Write, Event::ReadHangUp] as $event) {
            if ($event === $added || $this->watches($event)) {
                $events[] = $event;
            }
        }

        return $events;
    }
}
