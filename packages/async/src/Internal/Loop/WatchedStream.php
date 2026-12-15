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
    private const array DIRECTIONS = [Event::Read, Event::Write, Event::ReadHangUp];

    private readonly Watcher $watcher;

    /**
     * @var array<string, array<string, Suspension|(\Closure(): void)>>
     */
    private array $waiters = [];

    private ?Event $direction = null;

    private ?string $singleId = null;

    /**
     * @var null|Suspension|(\Closure(): void)
     */
    private null|Suspension|\Closure $single = null;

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
        $this->direction = $event;
        $this->singleId = $id;
        $this->single = $waiter;
    }

    /**
     * @param Suspension|(\Closure(): void) $waiter
     */
    public function add(string $id, Event $event, Suspension|\Closure $waiter, bool $edgeTriggered): void
    {
        if ($this->single !== null) {
            \assert($this->direction !== null);
            \assert($this->singleId !== null);
            $this->waiters[$this->direction->name][$this->singleId] = $this->single;
            $this->single = $this->singleId = $this->direction = null;
        } elseif ($this->waiters === []) {
            // The last wait just woke. flush() will apply the new direction and mode before polling.
            if (!$edgeTriggered) {
                $this->edgeTriggered = false;
            }

            $this->direction = $event;
            $this->singleId = $id;
            $this->single = $waiter;

            return;
        }

        if ($this->edgeTriggered && !$edgeTriggered) {
            // A second owner may need bytes already in PHP's read buffer.
            $this->watcher->modifyEvents($this->directions($event));
            $this->edgeTriggered = false;
        } elseif (!isset($this->waiters[$event->name])) {
            $events = $this->watcher->getWatchedEvents();

            if (!\in_array($event, $events, strict: true)) {
                $this->watcher->modifyEvents([...$events, $event]);
            }
        }

        $this->waiters[$event->name][$id] = $waiter;
    }

    public function remove(string $id, bool $wake = false): bool
    {
        if ($this->singleId === $id) {
            if ($wake) {
                \assert($this->single instanceof Suspension);
                $this->single->wake();
            }

            $this->single = $this->singleId = $this->direction = null;

            return true;
        }

        foreach (self::DIRECTIONS as $event) {
            $direction = $event->name;

            if (isset($this->waiters[$direction][$id])) {
                if ($wake) {
                    $waiter = $this->waiters[$direction][$id];
                    \assert($waiter instanceof Suspension);
                    $waiter->wake();
                }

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
        if ($this->single === null && $this->waiters === []) {
            if ($this->watcher->isActive()) {
                $this->watcher->remove();
            }

            return false;
        }

        $needed = $this->direction === null ? $this->directions() : [$this->direction];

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
        if ($this->single !== null) {
            \assert($this->singleId !== null);
            $waiter = $this->single;
            unset($registrations[$this->singleId]);
            $this->single = $this->singleId = $this->direction = null;

            if ($waiter instanceof Suspension) {
                $waiter->wake();
            } else {
                LOOP->queue($waiter);
            }
        } elseif (\count($this->waiters) === 1) {
            // With only one direction, both readiness and a failure wake every waiter.
            $this->wake(array_key_first($this->waiters), $registrations);
        } else {
            $failed = $this->watcher->hasTriggered(Event::Error) || $this->watcher->hasTriggered(Event::HangUp);

            foreach (self::DIRECTIONS as $event) {
                if (isset($this->waiters[$event->name]) && ($failed || $this->watcher->hasTriggered($event))) {
                    $this->wake($event->name, $registrations);
                }
            }
        }
    }

    /**
     * @param array<string, int> $registrations
     */
    private function wake(string $direction, array &$registrations): void
    {
        \assert(isset($this->waiters[$direction]));

        foreach ($this->waiters[$direction] as $id => $waiter) {
            unset($registrations[$id]);

            if ($waiter instanceof Suspension) {
                $waiter->wake();
            } else {
                LOOP->queue($waiter);
            }
        }
        unset($this->waiters[$direction]);
    }

    /**
     * @return list<Event>
     */
    private function directions(?Event $added = null): array
    {
        $events = [];

        foreach (self::DIRECTIONS as $event) {
            if ($event === $added || isset($this->waiters[$event->name])) {
                $events[] = $event;
            }
        }

        return $events;
    }
}
