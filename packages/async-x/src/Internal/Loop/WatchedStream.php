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

    public function addReader(Suspension $wait): void
    {
        if ($this->readers === [] && $this->writers !== []) {
            $this->watcher->modifyEvents([Event::Read, Event::Write]);
        }

        $this->readers[spl_object_id($wait)] = $wait;
    }

    public function addWriter(Suspension $wait): void
    {
        if ($this->writers === [] && $this->readers !== []) {
            $this->watcher->modifyEvents([Event::Read, Event::Write]);
        }

        $this->writers[spl_object_id($wait)] = $wait;
    }

    /**
     * Returns true once the last wait leaves.
     */
    public function remove(Suspension $wait): bool
    {
        $id = spl_object_id($wait);

        if (isset($this->readers[$id])) {
            unset($this->readers[$id]);

            if ($this->readers !== []) {
                return false;
            }

            $remaining = Event::Write;
        } elseif (isset($this->writers[$id])) {
            unset($this->writers[$id]);

            if ($this->writers !== []) {
                return false;
            }

            $remaining = Event::Read;
        } else {
            return false;
        }

        if ($this->readers === [] && $this->writers === []) {
            $this->watcher->remove();

            return true;
        }

        $this->watcher->modifyEvents([$remaining]);

        return false;
    }

    public function wakeReady(): void
    {
        $failed = $this->watcher->hasTriggered(Event::Error) || $this->watcher->hasTriggered(Event::HangUp);

        if ($failed || $this->watcher->hasTriggered(Event::Read)) {
            foreach ($this->readers as $reader) {
                $reader->wake();
            }
        }

        if ($failed || $this->watcher->hasTriggered(Event::Write)) {
            foreach ($this->writers as $writer) {
                $writer->wake();
            }
        }
    }
}
