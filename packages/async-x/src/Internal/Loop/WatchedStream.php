<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\Watcher;
use Thesis\AsyncX\Internal\Loop;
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
     * @var array<string, array<int, Suspension|(\Closure(): void)>>
     */
    private array $waiters = [];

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

    /**
     * @param Suspension|(\Closure(): void) $waiter
     */
    public function add(Event $event, Suspension|\Closure $waiter): void
    {
        if (!isset($this->waiters[$event->name])) {
            $events = $this->watcher->getWatchedEvents();
            if (!\in_array($event, $events, strict: true)) {
                $this->watcher->modifyEvents([...$events, $event]);
            }
        }

        $this->waiters[$event->name][spl_object_id($waiter)] = $waiter;
    }

    /**
     * @param Suspension|(\Closure(): void) $waiter
     */
    public function remove(Suspension|\Closure $waiter): bool
    {
        $id = spl_object_id($waiter);

        foreach ([Event::Read, Event::Write, Event::ReadHangUp] as $event) {
            $direction = $event->name;
            if (isset($this->waiters[$direction][$id])) {
                if (\count($this->waiters[$direction]) === 1) {
                    unset($this->waiters[$direction]);

                    return true;
                }

                unset($this->waiters[$direction][$id]);

                break;
            }
        }

        return false;
    }

    public function update(): bool
    {
        if ($this->waiters === []) {
            if ($this->watcher->isActive()) {
                $this->watcher->remove();
            }

            return false;
        }

        $events = $this->watcher->getWatchedEvents();
        $needed = array_values(array_filter($events, fn(Event $event) => isset($this->waiters[$event->name])));
        if ($needed !== $events) {
            $this->watcher->modifyEvents($needed);
        }

        return true;
    }

    public function wakeReady(Loop $loop): void
    {
        $failed = $this->watcher->hasTriggered(Event::Error) || $this->watcher->hasTriggered(Event::HangUp);
        foreach ($this->watcher->getWatchedEvents() as $event) {
            if ($failed || $this->watcher->hasTriggered($event)) {
                foreach ($this->waiters[$event->name] ?? [] as $waiter) {
                    if ($waiter instanceof Suspension) {
                        $waiter->wake();
                    } else {
                        $loop->queue($waiter);
                    }
                }
                unset($this->waiters[$event->name]);
            }
        }
    }
}
