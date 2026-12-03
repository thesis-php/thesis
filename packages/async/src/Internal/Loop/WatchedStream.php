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

    /**
     * @var array<string, array<string, Suspension|(\Closure(): void)>>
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
    public function add(string $id, Event $event, Suspension|\Closure $waiter): void
    {
        if (!isset($this->waiters[$event->name])) {
            $events = $this->watcher->getWatchedEvents();

            if (!\in_array($event, $events, strict: true)) {
                $this->watcher->modifyEvents([...$events, $event]);
            }
        }

        $this->waiters[$event->name][$id] = $waiter;
    }

    public function remove(string $id): bool
    {
        foreach ([Event::Read, Event::Write, Event::ReadHangUp] as $event) {
            $direction = $event->name;

            if (isset($this->waiters[$direction][$id])) {
                if (\count($this->waiters[$direction]) === 1) {
                    unset($this->waiters[$direction]);

                    return true;
                }

                unset($this->waiters[$direction][$id]);
                // A registration ID belongs to only one direction.
                // @infection-ignore Break_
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
        // modifyEvents() takes a list. At runtime it reads the values regardless of their keys.
        // @infection-ignore UnwrapArrayValues
        $needed = array_values(array_filter($events, fn(Event $event) => isset($this->waiters[$event->name])));

        if ($needed !== $events) {
            $this->watcher->modifyEvents($needed);
        }

        return true;
    }

    /**
     * @param array<string, int> $registrations
     */
    public function wakeReady(array &$registrations): void
    {
        $failed = $this->watcher->hasTriggered(Event::Error) || $this->watcher->hasTriggered(Event::HangUp);

        foreach ($this->watcher->getWatchedEvents() as $event) {
            if ($failed || $this->watcher->hasTriggered($event)) {
                foreach ($this->waiters[$event->name] ?? [] as $id => $waiter) {
                    unset($registrations[$id]);

                    if ($waiter instanceof Suspension) {
                        $waiter->wake();
                    } else {
                        LOOP->queue($waiter);
                    }
                }
                unset($this->waiters[$event->name]);
            }
        }
    }
}
